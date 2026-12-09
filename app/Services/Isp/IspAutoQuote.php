<?php

namespace App\Services\Isp;

use App\Models\Conversation;
use App\Models\Product;
use App\Models\Tenant;
use App\Support\MessageLog;
use App\Services\Bot\OrderCalculator;
use App\Services\Bot\QuotationService;
use App\Services\Catalog\Visibility;
use App\Services\Sales\SalesOwnership;
use App\Contracts\WhatsAppGateway;
use App\Support\BotTrace;
use App\Support\QuotationPipeline;

/**
 * The quotation the bot sends an Internet-provider customer from the chat (DishNet, 17 Nov 2026:
 * "send the customer an automatic quotation, Fiber or Starlink, so the customer feels comfortable").
 *
 * The model writes a hidden <<QUOTE {"items":[…]}>> line once the customer has chosen. Here:
 *   1. IspQuotePlan turns the names into visible catalogue products (or says why it can't);
 *   2. OrderCalculator prices them from the catalogue — the model's numbers are never used;
 *   3. QuotationService draws the Internet-provider PDF (one-time and monthly totals apart, terms only
 *      if published) and saves it, prepared by the customer's salesperson;
 *   4. the customer gets the PDF with a short summary, and the salesperson gets an alert to call.
 * A Starlink plan without a kit is never quoted (no subscription alone): the bot asks which kit.
 * When it cannot quote (an unknown product, a large job, no PDF engine), nothing is priced: the
 * customer is told their salesperson will prepare it, and the salesperson is alerted with the request.
 * Switch off with the tenant setting isp_auto_quote = false (the marker is then just removed).
 */
class IspAutoQuote
{
    public const HANDOFF = 'Your salesperson will prepare your quotation and send it to you shortly.';

    /** The model said a quotation was here, but none was made (live, 7 Dec 2026: "here is your updated quotation", nothing came). */
    public const SENT_LATER = 'Your salesperson will send you the updated quotation shortly.';

    /** About this many users or more: the Standard kit, not the Mini (published: "Standard … for a hotspot expecting 30+ users"). */
    public const MINI_MAX_USERS = 30;

    public const MINI_TOO_SMALL = 'For about %d people using it at the same time, the *%s* is the right kit: the Mini is made for fewer users. Shall I prepare your quotation with the *%s* instead?';

    public const LARGE = 'For a setup of about %d users you need a business plan, which your salesperson prices for you. They will prepare a custom quotation and contact you shortly.';

    public function __construct(private QuotationService $quotes, private OrderCalculator $calc, private SalesOwnership $owners) {}

    public static function enabled(Tenant $tenant): bool
    {
        return (bool) $tenant->setting('isp_auto_quote', true);
    }

    /** @return array{reply:string,sent:bool} reply '' when everything was already sent here */
    public function capture(Tenant $tenant, Conversation $convo, string $from, string $reply, WhatsAppGateway $gateway): array
    {
        $pos = stripos($reply, '<<QUOTE');
        if ($pos === false || ! self::enabled($tenant)) {
            // No quotation was made this turn: the reply may not say one is here (live, 7 Dec 2026).
            if (self::enabled($tenant)) {
                $had = $this->hadQuote($tenant, $from);
                if (self::claimsQuoteSent($reply, $had)) {
                    return ['reply' => $this->missingQuote($tenant, $from, trim((string) ($convo->customer_name ?? '')), $reply, $had), 'sent' => false];
                }
            }

            return ['reply' => $reply, 'sent' => false];
        }
        // "Send quotations of both" (live, 8 Dec 2026): the model wrote two <<QUOTE>> lines; only the first was made
        // and the second reached the customer as text. Each line is now its own quotation (up to MAX_QUOTES).
        $blocks = self::quoteBlocks($reply);
        if (count($blocks) > 1) {
            return $this->captureMany($tenant, $convo, $from, $reply, $blocks, $gateway);
        }

        return $this->captureOne($tenant, $convo, $from, $reply, $gateway);
    }

    public const OTHERS_LATER = 'Your salesperson will send you the other quotations shortly.';

    /** The most quotations made from one reply ("both", "the three options"). */
    public const MAX_QUOTES = 3;

    /** PURE. Every <<QUOTE …>> line in the reply, in order (an unclosed last one runs to the end). */
    public static function quoteBlocks(string $reply): array
    {
        preg_match_all('/<<QUOTE\b.*?(?:>>|$)/is', $reply, $m);

        return array_values(array_filter(array_map('trim', $m[0]), fn ($b) => $b !== ''));
    }

    /** PURE. The reply with every hidden <<…>> line removed. */
    public static function withoutMarkers(string $reply): string
    {
        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[ \t]*<<[A-Z_]+\b.*?(?:>>|$)[ \t]*/is', '', $reply)));
    }

    /**
     * Several quotations in one reply: each line made on its own (the model's text goes before the first, minus its
     * "here is your quotation" sentences: the PDFs and one closing message say that), then one closing message.
     */
    private function captureMany(Tenant $tenant, Conversation $convo, string $from, string $reply, array $blocks, WhatsAppGateway $gateway): array
    {
        $text = self::withoutQuoteClaims(self::withoutMarkers($reply));
        $after = null;
        $sent = 0;
        $other = [];
        foreach (array_slice($blocks, 0, self::MAX_QUOTES) as $i => $block) {
            $r = $this->captureOne($tenant, $convo, $from, ($i === 0 && $text !== '' ? $text . "\n" : '') . $block, $gateway);
            if ($r['sent']) {
                $sent++;
                $after ??= $r['reply'];
            } elseif (trim($r['reply']) !== '') {
                $other[] = trim($r['reply']);
            }
            if ($i === 0 && ! $r['sent'] && $text !== '') {
                $text = '';                                  // the text went with the first answer already
            }
        }
        // More lines than are made at once: the rest go to the salesperson, and the customer is told (Codex on #192).
        $rest = array_slice($blocks, self::MAX_QUOTES);
        if ($rest) {
            $asked = implode(' / ', array_map(fn ($b) => implode(', ', array_map(fn ($i) => $i['qty'] . ' x ' . $i['name'], IspQuotePlan::items($b))), $rest));
            $name = trim((string) ($convo->customer_name ?? '')) ?: IspQuotePlan::customerName($blocks[0]);
            $other[] = $this->handoff($tenant, $from, $name, '', 'asked for ' . count($blocks) . ' quotations; the bot sent the first ' . self::MAX_QUOTES
                . ' — please send the other ' . count($rest) . ' (' . mb_substr($asked, 0, 300) . ')', self::OTHERS_LATER);
        }
        if ($after !== null && $sent > 1) {
            $after = str_replace('Here is your quotation', 'Here are your quotations', $after);
        }
        $parts = array_values(array_unique(array_filter(array_merge($other, [$after]))));

        return ['reply' => trim(implode("\n\n", $parts)), 'sent' => $sent > 0];
    }

    /** One <<QUOTE>> line: priced from the catalogue, drawn, sent; or the reason it cannot be. */
    private function captureOne(Tenant $tenant, Conversation $convo, string $from, string $reply, WhatsAppGateway $gateway): array
    {
        $pos = stripos($reply, '<<QUOTE');
        $end = strpos($reply, '>>', $pos);
        $block = $end === false ? substr($reply, $pos) : substr($reply, $pos, $end + 2 - $pos);
        // No hidden line ever reaches the customer, whatever else the model wrote.
        $clean = self::withoutMarkers(substr($reply, 0, $pos) . ($end === false ? '' : substr($reply, $end + 2)));
        // The name the customer gave in the chat travels in the hidden line (live, 17 Nov 2026: "My name
        // is peter" was said, and the quotation was billed to a bare phone number).
        $name = trim((string) ($convo->customer_name ?? '')) ?: IspQuotePlan::customerName($block);

        try {
            $catalogue = $this->catalogue($tenant);
            $plan = IspQuotePlan::plan(IspQuotePlan::items($block), $catalogue, (bool) $tenant->setting('isp_starlink_plan_needs_kit', true));
            // A large setup is a custom (Priority) job for the salesperson, whatever the model chose.
            // Live, 17 Nov 2026: "not like 250 people" was quoted the Residential plan (published for about
            // 50 users). Read from the customer's own messages, not from the model.
            // Only a Starlink plan has this ceiling (Residential "up to about 50 active users"; Priority above,
            // priced by Sales). Fiber's published guidance has no upper limit.
            // Before the kit question too (Codex on #175): 50+ users never get "which kit?" for a Residential plan.
            $starlinkPlan = ($plan['ok'] || $plan['reason'] === 'no_kit') && (bool) array_filter($plan['lines'], fn ($l) => ($catalogue[$l['name']]['service_line'] ?? null) === 'starlink' && ($catalogue[$l['name']]['billing'] ?? null) === 'monthly');
            $users = $starlinkPlan ? IspQuotePlan::users($this->customerTexts($tenant, $from)) : 0;
            $maxUsers = (int) $tenant->setting('isp_auto_quote_max_users', 50);
            if ($maxUsers > 0 && $users >= $maxUsers) {
                QuotationPipeline::stage($tenant->id, $from, 'isp_handoff', false, '', "large setup: {$users} users");

                return ['reply' => $this->handoff($tenant, $from, $name, $clean, "has a large setup (about {$users} users) — prepare a custom (Priority) quotation", sprintf(self::LARGE, $users)), 'sent' => false];
            }
            // 30+ users on the Mini: the published guidance is the Standard kit (live, 7 Dec 2026: 45 users were quoted
            // the Mini). The customer's own choice of the Mini stands; the salesperson confirms it.
            if ($plan['ok']) {
                $texts = $this->customerTexts($tenant, $from);
                $mini = self::miniTooSmall(array_column($plan['lines'], 'name'), IspQuotePlan::kits($catalogue), IspQuotePlan::users($texts), $texts,
                    (int) $tenant->setting('isp_mini_max_users', self::MINI_MAX_USERS));
                if ($mini !== null) {
                    QuotationPipeline::stage($tenant->id, $from, 'isp_mini_too_small', false, '', "{$mini['users']} users: offered {$mini['kit']}");

                    return ['reply' => trim(self::withoutQuoteClaims($clean) . "\n\n" . sprintf(self::MINI_TOO_SMALL, $mini['users'], $mini['kit'], $mini['kit'])), 'sent' => false];
                }
            }
            // A Starlink plan with no kit: no subscription alone (DishNet, 21 Nov 2026). The customer chooses
            // the kit — the bot asks, nothing is priced, nobody needs alerting yet.
            $kits = IspQuotePlan::kits($catalogue);
            if ($plan['reason'] === 'no_kit' && $kits) {
                QuotationPipeline::stage($tenant->id, $from, 'isp_no_kit', false, '', 'plan without a kit: asked which kit');

                return ['reply' => trim(self::withoutQuoteClaims($clean) . "\n\n" . IspQuotePlan::kitQuestion($kits)), 'sent' => false];
            }
            if (! $plan['ok']) {
                $asked = implode(', ', array_map(fn ($i) => $i['qty'] . ' x ' . $i['name'], IspQuotePlan::items($block)));
                QuotationPipeline::stage($tenant->id, $from, 'isp_handoff', false, '', $plan['reason'] . ': ' . mb_substr($asked, 0, 200));

                return ['reply' => $this->handoff($tenant, $from, $name, $clean, "asked for a quotation ({$asked}) — prepare it ({$plan['reason']})"), 'sent' => false];
            }
            if (! $this->quotes->available() || ! method_exists($gateway, 'sendDocument')) {
                QuotationPipeline::stage($tenant->id, $from, 'isp_handoff', false, '', 'no PDF engine / gateway cannot send documents');

                return ['reply' => $this->handoff($tenant, $from, $name, $clean, 'asked for a quotation — the automatic PDF is unavailable, please send it'), 'sent' => false];
            }

            // Priced by the catalogue calculator; every line must be the product the plan chose.
            $quote = $this->calc->quote($tenant, array_map(fn ($l) => ['query' => $l['name'], 'qty' => $l['qty']], $plan['lines']), $from, false);
            $got = array_map(fn ($l) => ! empty($l['matched']) ? (string) $l['name'] : '', $quote['lines']);
            if ($got !== array_column($plan['lines'], 'name')) {
                QuotationPipeline::stage($tenant->id, $from, 'isp_handoff', false, '', 'priced lines differ from the chosen products');

                return ['reply' => $this->handoff($tenant, $from, $name, $clean, 'asked for a quotation — please prepare it'), 'sent' => false];
            }

            // The name first, so a reused quotation still leaves it on the customer's record; a recent
            // quotation without a name is not reused once the customer has given one (Codex on #163).
            $this->rememberName($tenant, $from, $name);
            $again = $this->recent($tenant, $from, $quote);
            if ($again && ($name === '' || trim((string) $again->customer_name) !== '')) {
                BotTrace::log($tenant->id, 'isp', $from, 'isp_quote_reused', (string) $again->quote_no);

                return ['reply' => trim($clean . "\n\nThat's your quotation *{$again->quote_no}* from earlier — the same items, still valid \u{1F44D}"), 'sent' => false];
            }

            // The customer's salesperson owns the quotation (prepared-by on the PDF) and is alerted.
            $owner = $this->owners->ownerForEnquiry($tenant, $from, $name !== '' ? $name : null);
            $this->rememberName($tenant, $from, $name);
            $doc = $this->quotes->generate($tenant, $from, $name, $quote);
            if (! $doc) {
                QuotationPipeline::stage($tenant->id, $from, 'isp_handoff', false, '', 'generate() returned null');

                return ['reply' => $this->handoff($tenant, $from, $name, $clean, 'asked for a quotation — the PDF failed, please send it'), 'sent' => false];
            }
            $row = $this->quotes->persist($tenant, $from, $name, $quote, $doc, 'bot');
            QuotationPipeline::stage($tenant->id, $from, 'isp_quote_sent', true, (string) $doc['no'], $plan['added'] ? 'added: ' . implode(', ', $plan['added']) : '');

            $cur = (string) $doc['currency'];
            $dec = \App\Services\Pricing::decimalsForCurrency($cur);
            $days = ((int) $tenant->setting('quote_validity_days', 14)) ?: 14;
            $caption = self::caption((string) $doc['no'], $cur, (float) $doc['total'], (float) ($doc['monthly_total'] ?? 0), $days, $dec);
            $opens = IspSalesTurn::opensAt($tenant);
            $after = self::afterText($owner?->name, $owner?->phone, $opens);

            if ($clean !== '') {
                $gateway->sendText((string) $tenant->whatsapp_instance, $from, $clean);
                MessageLog::record($tenant->id, $from, $tenant->whatsapp_instance, 'out', 'bot', $clean, null, null, ['via' => 'ai']);
            }
            if ($gateway instanceof \App\Services\Bot\CollectorGateway) {
                $res = $row ? $gateway->sendDocument('', $from, $row->canonicalPortalUrl(), 'Quotation ' . $doc['no'], '') : ['error' => 'not_saved'];
            } else {
                // Meta's Cloud API takes only a public link; Evolution takes the PDF itself.
                $media = $gateway instanceof \App\Services\WhatsApp\CloudApiGateway
                    ? ($row ? $row->canonicalPortalUrl() . '/pdf' : '')
                    : (string) (($doc['b64'] ?? '') !== '' ? $doc['b64'] : ($doc['url'] ?? ''));
                $res = $media !== '' ? $gateway->sendDocument((string) $tenant->whatsapp_instance, $from, $media, (string) $doc['fileName'], $caption) : ['error' => 'no_media'];
            }
            if (! self::delivered($res)) {
                // Saved but not delivered: never tell the customer it is there. Their salesperson sends it.
                QuotationPipeline::stage($tenant->id, $from, 'isp_not_delivered', false, (string) $doc['no'], mb_substr(json_encode($res) ?: '', 0, 200));
                $this->alert($tenant, $owner, "\u{26A0}\u{FE0F} Quotation {$doc['no']} for " . ($name !== '' ? $name . ' ' : '') . CallbackNumber::label($tenant, $from) . " was saved but WhatsApp did not deliver the PDF — please send it from Quotations.");

                return ['reply' => self::timed(self::HANDOFF, IspSalesTurn::opensAt($tenant)), 'sent' => false];
            }
            MessageLog::record($tenant->id, $from, $tenant->whatsapp_instance, 'out', 'bot', "[quotation {$doc['no']}] " . $caption, null, null, ['via' => 'ai', 'kind' => 'quotation', 'quote_no' => $doc['no']]);

            $this->alert($tenant, $owner, "\u{1F4C4} *Quotation {$doc['no']} sent* by the bot to " . ($name !== '' ? $name . ' ' : '') . CallbackNumber::label($tenant, $from) . "\n"
                . implode("\n", array_map(fn ($l) => '• ' . $l['qty'] . ' x ' . $l['name'], $plan['lines'])) . "\n"
                . str_replace("\n", ' • ', $caption) . "\n" . ($opens !== null ? "\u{1F319} Sent after office hours: call them when the office opens ({$opens})" : 'Call them today') . ': confirm coverage at their location and book the installation.');

            return ['reply' => $after, 'sent' => true];
        } catch (\Throwable $e) {
            report($e);
            // why, in the step log: a failure must be diagnosable, not guessed
            QuotationPipeline::stage($tenant->id, $from, 'isp_failed', false, '', mb_substr(class_basename($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine(), 0, 250));

            return ['reply' => $this->handoff($tenant, $from, $name, $clean, 'asked for a quotation — the automatic one failed, please send it'), 'sent' => false];
        }
    }

    /** PURE. Did the gateway accept the document? (Gateways report a refusal in the result; they do not throw.) */
    public static function delivered($res): bool
    {
        if (! is_array($res)) {
            return false;
        }
        if (isset($res['error']) || ($res['_ok'] ?? true) === false) {
            return false;
        }
        $status = $res['status'] ?? null;

        return ! (is_numeric($status) && (int) $status >= 400);
    }

    /** PURE. The line under the PDF: one-time and monthly kept apart, like the PDF itself. */
    public static function caption(string $no, string $cur, float $oneOff, float $monthly, int $days, int $dec = 2): string
    {
        $f = fn (float $v) => $cur . ' ' . number_format($v, $dec);
        $out = "\u{1F4C4} Quotation {$no}";
        if ($oneOff > 0) {
            $out .= "\nOne-time: " . $f($oneOff);
        }
        if ($monthly > 0) {
            $out .= "\nMonthly: " . $f($monthly);
        }

        return $out . "\nValid {$days} days.";
    }

    /** PURE. What the customer reads after the PDF: who will call them, and how to go ahead. */
    public static function afterText(?string $salesName, ?string $salesPhone, ?string $opens = null): string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $salesPhone) ?? '';
        $who = trim((string) $salesName) !== ''
            ? '*' . trim((string) $salesName) . '*' . ($digits !== '' ? ' (+' . $digits . ')' : '') . ', your salesperson,'
            : 'Your salesperson';

        $when = $opens !== null ? " when our office opens ({$opens})" : '';

        return "Here is your quotation \u{1F446}\n\n{$who} will call you{$when} to confirm coverage at your exact location and book the installation.\n\nIf you're happy with it, just reply *YES* and we'll take it from there. Any question about it, ask me here.";
    }

    /**
     * PURE. A hand-off line, timed: outside office hours "shortly" becomes "when our office opens
     * (tomorrow at 9:00 AM)" (DishNet, 17 Nov 2026: "if the bot replied at night, tell them our team
     * member will call in the morning during office hours").
     */
    public static function timed(string $line, ?string $opens): string
    {
        return $opens === null ? $line : str_replace('shortly', "when our office opens ({$opens})", $line);
    }

    /** Visible, priced products by exact name, with how each is billed and which service it belongs to. */
    private function catalogue(Tenant $tenant): array
    {
        $hidden = Visibility::hiddenCategories($tenant);
        $out = [];
        foreach (Product::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('active', true)->whereNull('archived_at')->where('price', '>', 0)->get() as $p) {
            if (Visibility::isHidden((string) ($p->category ?? ''), $p->hidden ?? null, $hidden)) {
                continue;
            }
            $out[(string) $p->name] = ['billing' => $p->billing, 'service_line' => $p->service_line, 'category' => $p->category];
        }

        return $out;
    }

    /** The same quotation already sent to this customer in the last 24 hours, if any. */
    private function recent(Tenant $tenant, string $from, array $quote): ?\App\Models\Quotation
    {
        $want = [];
        foreach ($quote['lines'] as $l) {
            $want[] = mb_strtolower((string) $l['name']) . '|' . (int) $l['qty'];
        }
        sort($want);
        $rows = \App\Models\Quotation::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('customer_phone', $from)
            ->whereNotIn('status', ['void', 'declined', 'expired', 'archived'])->where('created_at', '>=', now()->subHours(24))
            ->with('items')->orderByDesc('id')->limit(3)->get();
        foreach ($rows as $q) {
            $have = [];
            foreach ($q->items as $it) {
                $have[] = mb_strtolower((string) $it->name) . '|' . (int) $it->qty;
            }
            sort($have);
            if ($have === $want) {
                return $q;
            }
        }

        return null;
    }

    /** No automatic quotation: tell the customer plainly and give the salesperson the request. */
    private function handoff(Tenant $tenant, string $from, string $name, string $clean, string $what, string $line = self::HANDOFF): string
    {
        $owner = null;
        try {
            $owner = $this->owners->ownerForEnquiry($tenant, $from, $name !== '' ? $name : null);
            $this->rememberName($tenant, $from, $name);
        } catch (\Throwable $e) {
            report($e);
        }
        $opens = IspSalesTurn::opensAt($tenant);
        $this->alert($tenant, $owner, "\u{1F4DD} " . ($name !== '' ? $name . ' ' : '') . CallbackNumber::label($tenant, $from) . " {$what}."
            . ($opens !== null ? "\n\u{1F319} Sent after office hours: contact them when the office opens ({$opens})." : ''));

        return trim(self::withoutQuoteClaims($clean) . "\n\n" . self::timed($line, $opens));
    }

    /**
     * PURE. The Mini was chosen for a setup the Mini is not suggested for: the Standard kit to offer, and the users.
     * Null when the Mini is not on the quotation, fewer users were mentioned, the customer asked for the Mini by
     * name, or there is no other kit to offer.
     *
     * @return array{kit:string,users:int}|null
     */
    public static function miniTooSmall(array $lineNames, array $kits, int $users, array $customerTexts, int $max): ?array
    {
        $isMini = fn ($n) => (bool) preg_match('/\bmini\b/i', (string) $n);
        if ($max <= 0 || $users < $max || ! array_filter($lineNames, $isMini)) {
            return null;
        }
        if (self::choseMini($customerTexts)) {
            return null;                                     // their own choice
        }
        $others = array_values(array_filter($kits, fn ($k) => ! $isMini($k)));
        $std = array_values(array_filter($others, fn ($k) => (bool) preg_match('/\bstandard\b/i', (string) $k)));
        $kit = $std[0] ?? ($others[0] ?? null);

        return $kit === null ? null : ['kit' => (string) $kit, 'users' => $users];
    }

    /** Words that may stand between "here is" and "quotation" in a claim that one is attached. */
    private const FILLER = '(?:(?:your|the|a|an|updated|new|revised|full|pdf|again|it|for you|now)\s+){0,4}';

    /** "Here is your updated quotation", "resending the quotation": none was made this turn, so always untrue here. */
    private const SENT_NOW = '/\b(here is|here\'s|here it is|attached is|i have attached|i\'ve attached|resend(?:ing)?|sending you|i am sending|i\'m sending)\s+' . self::FILLER . '(quotation|quote)\b|\b(quotation|quote)\s+(?:is|has been) attached\b/iu';

    /** "I have sent you the quotation": true only when this customer really has a recent quotation. */
    private const SENT_BEFORE = '/\b(i have sent|i\'ve sent|i sent|we sent|we have sent|sent you)\s+' . self::FILLER . '(quotation|quote)\b|\b(quotation|quote)\b.{0,20}\b(has been sent|was sent|sent to you)\b/iu';

    private const ORDER_CLAIM = '/\b(order|booking|installation)\b.{0,25}\b(is |has been |was )?(confirmed|placed|created|booked)\b|\bconfirmed your (order|booking)\b/iu';

    /** PURE. The reply's sentences; a question ("Shall I send you the quotation?") is never a claim. */
    private static function claimSentences(string $text): array
    {
        return preg_split('/(?<=[.!?\x{1F4C4}])\s+/u', trim(preg_replace('/<<[A-Z_]+.*?>>/s', '', $text) ?? $text)) ?: [];
    }

    private static function isClaim(string $sentence, bool $hadQuote, bool $orders): bool
    {
        if (str_ends_with(rtrim($sentence), '?')) {
            return false;
        }

        return (bool) (preg_match(self::SENT_NOW, $sentence) || (! $hadQuote && preg_match(self::SENT_BEFORE, $sentence)) || ($orders && preg_match(self::ORDER_CLAIM, $sentence)));
    }

    /**
     * PURE. Did the customer clearly choose the Mini ("I want the Mini", "Mini please", "the mini")? A question about it
     * ("is the mini enough?") or a refusal ("not the mini") is not a choice (Codex on #191).
     */
    public static function choseMini(array $customerTexts): bool
    {
        foreach ($customerTexts as $t) {
            $t = mb_strtolower(trim((string) $t));
            if (! preg_match('/\bmini\b/u', $t) || str_contains($t, '?')) {
                continue;
            }
            if (preg_match('/\b(no|not|don\'?t|dont|do not|never|instead of|rather than|without|other than)\b[^.!]{0,25}\bmini\b/u', $t)) {
                continue;
            }
            if (preg_match('/\b(i want|i need|i\'ll take|i will take|i take|give me|i prefer|i choose|i\'d like|i would like|go with|take the|we want|we need|we\'ll take|we prefer|i\'ll go|i will go|buy)\b[^.!]{0,25}\bmini\b|\bmini\b[^.!]{0,15}\b(please|is fine|is ok(?:ay)?|is good|for me|will do)\b|^(?:the |a |starlink )*mini(?: kit| gen ?4| \(gen 4\))?\s*[.!]*$/u', $t)) {
                return true;
            }
        }

        return false;
    }

    /** PURE. Does the reply say a quotation is here (or was sent, when none was)? */
    public static function claimsQuoteSent(string $text, bool $hadQuote = false): bool
    {
        foreach (self::claimSentences($text) as $sentence) {
            if (self::isClaim($sentence, $hadQuote, false)) {
                return true;
            }
        }

        return false;
    }

    /** PURE. The text without untrue claims that a quotation was sent or that an order was confirmed. */
    public static function withoutSentClaims(string $text, bool $hadQuote = false): string
    {
        $kept = array_filter(self::claimSentences($text), fn ($s) => ! self::isClaim($s, $hadQuote, true));

        return trim(implode(' ', $kept));
    }

    /** Was this customer really sent a quotation PDF in the last 14 days? Delivered, not just saved (Codex on #191). */
    private function hadQuote(Tenant $tenant, string $from): bool
    {
        return \App\Models\Message::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('customer_phone', $this->digits($from))
            ->where('direction', 'out')->where('meta->kind', 'quotation')->where('created_at', '>=', now()->subDays(14))->exists();
    }

    /** A quotation was claimed but none was made: the claim goes, the salesperson is asked to send it (once in 30 minutes). */
    private function missingQuote(Tenant $tenant, string $from, string $name, string $reply, bool $hadQuote): string
    {
        $clean = self::withoutSentClaims($reply, $hadQuote);
        BotTrace::log($tenant->id, 'isp', $from, 'isp_quote_claimed', 'no quotation was made: claim removed');
        if (! \Illuminate\Support\Facades\Cache::add("isp_quote_claimed:{$tenant->id}:{$from}", 1, now()->addMinutes(30))) {
            return trim($clean . "\n\n" . self::timed(self::SENT_LATER, IspSalesTurn::opensAt($tenant)));
        }

        return $this->handoff($tenant, $from, $name, $clean, 'asked for an (updated) quotation the bot could not prepare — please send it', self::SENT_LATER);
    }

    /**
     * The customer said yes to a quotation (the model's <<ACCEPT_QUOTE>>). An Internet provider's sale needs a
     * coverage check, an installation date and payment, so no order is made from the chat (live, 7 Dec 2026: "Yes,
     * please" — to resend the paper — became Order ORD-5 with a "before we deliver" message). The salesperson is
     * told, once per quotation; the customer is told they will call.
     */
    public function accepted(Tenant $tenant, string $from, \App\Models\Quotation $q, string $reply): string
    {
        $owner = null;
        try {
            $owner = $this->owners->ownerForEnquiry($tenant, $from, trim((string) $q->customer_name) ?: null);
        } catch (\Throwable $e) {
            report($e);
        }
        $opens = IspSalesTurn::opensAt($tenant);
        if (\Illuminate\Support\Facades\Cache::add("isp_quote_accepted:{$tenant->id}:{$q->quote_no}", 1, now()->addDay())) {
            $this->alert($tenant, $owner, "\u{2705} " . CallbackNumber::label($tenant, $from) . " said YES to quotation {$q->quote_no}. Call them to confirm coverage at their location, the installation date and payment. Nothing was ordered automatically."
                . ($opens !== null ? "\n\u{1F319} Sent after office hours: call them when the office opens ({$opens})." : ''));
        }
        BotTrace::log($tenant->id, 'isp', $from, 'isp_quote_accepted', (string) $q->quote_no);
        $who = $owner && trim((string) $owner->name) !== '' ? '*' . trim((string) $owner->name) . '*, your salesperson,' : 'Your salesperson';
        $when = $opens !== null ? " when our office opens ({$opens})" : ' shortly';

        return trim(self::withoutSentClaims($reply, true) . "\n\n" . "Thank you! {$who} will call you{$when} to confirm coverage at your exact location, the installation date and payment.");
    }

    /**
     * The customer said yes, but there is no open, valid quotation (expired, or none): no order, no "confirmed"; the
     * salesperson is asked (once a day) to send a new quotation (Codex on #191).
     */
    public function acceptedNone(Tenant $tenant, string $from, string $reply): string
    {
        $owner = null;
        try {
            $owner = $this->owners->ownerForEnquiry($tenant, $from, null);
        } catch (\Throwable $e) {
            report($e);
        }
        $opens = IspSalesTurn::opensAt($tenant);
        if (\Illuminate\Support\Facades\Cache::add("isp_quote_accepted_none:{$tenant->id}:{$from}", 1, now()->addDay())) {
            $this->alert($tenant, $owner, "\u{2705} " . CallbackNumber::label($tenant, $from) . ' wants to go ahead, but has no valid quotation (it expired). Please send a new quotation and call them. Nothing was ordered automatically.');
        }
        BotTrace::log($tenant->id, 'isp', $from, 'isp_quote_accepted', 'no valid quotation');
        $who = $owner && trim((string) $owner->name) !== '' ? '*' . trim((string) $owner->name) . '*, your salesperson,' : 'Your salesperson';
        $when = $opens !== null ? " when our office opens ({$opens})" : ' shortly';

        return trim(self::withoutSentClaims($reply, false) . "\n\n" . "Thank you! {$who} will send you an up-to-date quotation and call you{$when} to confirm coverage, the installation date and payment.");
    }

    /** PURE. The model's text minus any sentence saying a quotation is here or on its way (none is). */
    public static function withoutQuoteClaims(string $text): string
    {
        $kept = [];
        foreach (preg_split('/(?<=[.!?\x{1F4C4}])\s+/u', trim($text)) ?: [] as $sentence) {
            if (preg_match('/\b(here is|here\'s|sending|attached|i will prepare|i\'ll prepare|preparing)\b.{0,40}\bquotation\b/iu', $sentence)) {
                continue;
            }
            $kept[] = $sentence;
        }

        return trim(implode(' ', $kept));
    }

    /** The customer's own recent messages (for what they said about their setup). */
    private function customerTexts(Tenant $tenant, string $from): array
    {
        return \App\Models\Message::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('customer_phone', $from)
            // the last 30 days by time: history copied from the phone has new ids but old dates
            ->where('direction', 'in')->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('created_at')->limit(20)->pluck('body')->map(fn ($b) => (string) $b)->all();
    }

    /** Keep the name the customer gave on their record when it has none yet. */
    private function rememberName(Tenant $tenant, string $from, string $name): void
    {
        if ($name === '') {
            return;
        }
        \App\Models\CustomerProfile::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('phone', $this->digits($from))
            ->where(fn ($q) => $q->whereNull('name')->orWhere('name', ''))->update(['name' => mb_substr($name, 0, 120)]);
    }

    private function alert(Tenant $tenant, ?\App\Models\User $owner, string $text): void
    {
        try {
            $to = $owner && $this->digits((string) $owner->phone) !== '' ? [$this->digits((string) $owner->phone)] : $tenant->ownerAlertNumbers();
            foreach ($to as $n) {
                \App\Jobs\NotifyOwner::dispatch($tenant->id, $text, (string) $n);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function digits(string $s): string
    {
        return preg_replace('/[^0-9]/', '', $s) ?? '';
    }
}
