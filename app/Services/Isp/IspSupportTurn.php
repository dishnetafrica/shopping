<?php

namespace App\Services\Isp;

use App\Models\Tenant;
use App\Models\WhatsappChannel;
use App\Services\Sales\Brain\SalesBrain;
use App\Support\BotTrace;
use Illuminate\Support\Facades\Cache;

/**
 * The Technical Support number of an Internet provider, answered by the bot as a support engineer (DishNet,
 * 5 Dec 2026: +211 921 443 002 moves to ShopBot; the Hybrid plugin's own auto-reply on it is switched off).
 *
 *   promptBlock()  given last, so it outranks the sales rules: triage one question at a time, fix only with the
 *                  steps management PUBLISHED (Sales Brain: support guides, technical, FAQ), never promise a
 *                  refund, credit, visit or repair time, never ask for a password; escalate the rest with a
 *                  hidden <<ESCALATE {...}>> line.
 *   afterReply()   the price/coverage guard; no quotation ever goes out from the support line; the <<ESCALATE>>
 *                  line (or a promise that someone will follow up) alerts the support engineers once per
 *                  customer per 2 hours, with the summary the bot wrote.
 */
class IspSupportTurn
{
    public function __construct(private SalesBrain $brain) {}

    /** Is this message on the business's Technical Support number? */
    public static function isSupportLine(Tenant $tenant, ?string $instance): bool
    {
        try {
            return \App\Support\Vertical::of($tenant) === \App\Support\Vertical::ISP
                && WhatsappChannel::isSupport((int) $tenant->id, (string) $instance);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public const RULES = "\n\nTHIS CHAT IS ON THE TECHNICAL SUPPORT LINE (these rules come last and outrank every rule above, including SUPPORT and everything about selling):\n"
        . "You are the business's technical support assistant, on the Technical Support number itself: never send the customer to another support number. The customer most likely already has our service and needs help.\n"
        . "- FIRST understand the problem, ONE question at a time, only what you still need: which service (Starlink or Fiber), what exactly is wrong (no internet, slow, a light on the router or dish, Wi-Fi password, moving the equipment, billing), and since when. Use what they already said.\n"
        . "- FIX ONLY WITH APPROVED STEPS: the troubleshooting steps you give must be written in APPROVED SALES KNOWLEDGE (support guides, technical information, FAQ). Give one step at a time and ask what happened. Never invent steps or use general knowledge about other providers or countries.\n"
        . "- NEVER: ask for a password, PIN, one-time code or card details; promise a refund, credit, compensation, discount, a technician visit date or time, or a repair time; say a fault is fixed unless the customer says it works; change anything on their account; discuss another customer.\n"
        . "- ACCOUNT, BILLING, SUSPENSION: use only CUSTOMER ACCOUNT FACTS below if they are given. If they are not given, do not guess: say the team will check their account.\n"
        . "- PAYMENTS: send them to the payment page or the Accounts number exactly as written in APPROVED SALES KNOWLEDGE; never share bank details yourself.\n"
        . "- BUYING something new (a kit, a plan, an upgrade): answer briefly from APPROVED SALES KNOWLEDGE and give the Sales number; never prepare a quotation here and never write a <<QUOTE>> line.\n"
        . "- ESCALATE to an engineer when the approved steps did not fix it, it is a hardware fault, many customers or an area seem affected, they ask for an engineer or a visit, they want to move or relocate the equipment, they are angry or complaining, or you are not sure. Tell them an engineer from the support team will contact them (give the support hours exactly as written), and END your reply with ONE hidden line:\n"
        . "<<ESCALATE {\"service\":\"starlink|fiber|unknown\",\"issue\":\"short title\",\"summary\":\"what is wrong, since when, where\",\"tried\":\"steps already tried\"}>>\n"
        . "  The customer never sees that line. Escalate once per problem, not on every message.\n";

    /** What the model is told on the support line (given after everything else). */
    public function promptBlock(Tenant $tenant, string $from): string
    {
        $facts = '';
        try {
            $facts = app(\App\Services\Isp\UcrmFacts::class)->block($tenant, $from);
        } catch (\Throwable $e) {
            report($e);
        }

        return self::RULES . ($facts !== '' ? $facts : "\nCUSTOMER ACCOUNT FACTS: not available for this chat.\n");
    }

    /**
     * PURE. The hidden escalation line, if any: its fields, and the reply without it.
     *
     * @return array{reply:string,escalation:?array{service:string,issue:string,summary:string,tried:string}}
     */
    public static function takeEscalation(string $reply): array
    {
        $esc = null;
        if (preg_match('/<<ESCALATE\s*(\{.*?\})?\s*>>/s', $reply, $m)) {
            $d = json_decode((string) ($m[1] ?? ''), true);
            $d = is_array($d) ? $d : [];
            $s = fn ($k) => mb_substr(trim((string) ($d[$k] ?? '')), 0, 300);
            $esc = ['service' => in_array($s('service'), ['starlink', 'fiber'], true) ? $s('service') : 'unknown',
                'issue' => $s('issue'), 'summary' => $s('summary'), 'tried' => $s('tried')];
        }
        $clean = trim((string) preg_replace('/\n?<<ESCALATE.*?>>/s', '', $reply));

        return ['reply' => $clean, 'escalation' => $esc];
    }

    /** PURE. Did the reply tell the customer an engineer / the support team will contact or visit them? */
    public static function promisesEngineer(string $reply): bool
    {
        $r = mb_strtolower(IspQuotePlan::plain(trim((string) preg_replace('/<<[A-Z_]+.*?>>/s', '', $reply))));

        return (bool) preg_match('/\b(?:an? |our |the )?(?:support |technical )?(?:engineer|technician|support team|technical team|support staff)s?\b(?: from (?:our|the) (?:support|technical) team)?\s+(?:will|shall|is going to|are going to)\b.{0,40}\b(?:contact|call|reach out|get in touch|follow up|visit|check|come)\b/u', $r);
    }

    /** PURE. No quotation, order or document marker ever leaves the support line. */
    public static function withoutSalesMarkers(string $reply): string
    {
        return trim((string) preg_replace('/\n?<<(?:QUOTE|ACCEPT_QUOTE|ORDER|SEND|SOURCING)\b.*?>>/s', '', $reply));
    }

    /** PURE. The alert the support engineers read. */
    public static function alertText(string $business, string $customer, string $customerText, ?array $esc, string $reply): string
    {
        $lines = ["\u{1F6E0}\u{FE0F} *{$business} support: a customer needs an engineer* — {$customer}"];
        if ($esc) {
            $lines[] = 'Service: ' . ucfirst($esc['service']) . ($esc['issue'] !== '' ? ' · ' . $esc['issue'] : '');
            if ($esc['summary'] !== '') {
                $lines[] = 'Problem: ' . $esc['summary'];
            }
            if ($esc['tried'] !== '') {
                $lines[] = 'Already tried: ' . $esc['tried'];
            }
        }
        $lines[] = 'Customer: "' . mb_substr(trim($customerText), 0, 200) . '"';
        $lines[] = 'Bot: "' . mb_substr(trim($reply), 0, 200) . '"';
        $lines[] = 'Reply to them in the WhatsApp chat on the support number: the bot steps back when you write.';

        return implode("\n", $lines);
    }

    /** The support engineers' WhatsApp numbers (setting support_alert_phone), else the owner alert numbers. */
    public static function engineers(Tenant $tenant): array
    {
        return self::numbers((string) $tenant->setting('support_alert_phone', '')) ?: $tenant->ownerAlertNumbers();
    }

    /** PURE. Numbers typed as "+211 955 000 001, 211955000002": split on commas, semicolons and new lines only. */
    public static function numbers(string $raw): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n) ?? '', preg_split('/[,;\r\n]+/', $raw) ?: []), fn ($n) => strlen($n) >= 8)));
    }

    public function afterReply(Tenant $tenant, string $from, string $customerText, string $reply): string
    {
        try {
            ['reply' => $out, 'escalation' => $esc] = self::takeEscalation(self::withoutSalesMarkers($reply));
            // The same guard as sales: no amount that is not a catalogue price or published, no coverage claim.
            $published = $this->brain->published($tenant);
            [$amounts, $places] = IspSalesTurn::allowed($published);
            $prices = \App\Models\Product::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('active', true)->pluck('price')
                ->map(fn ($p) => (float) $p)->filter(fn ($p) => $p > 0)->values()->all();
            $g = IspReplyGuard::clean($out, array_merge($amounts, $prices, \App\Services\Travel\Conversation\ReplyGuard::amounts($customerText)), $places);
            if ($g['price_hits'] + $g['coverage_hits'] > 0) {
                BotTrace::log($tenant->id, 'isp', $from, 'isp_price_stripped', mb_substr('support x' . ($g['price_hits'] + $g['coverage_hits']) . ': ' . implode(' | ', $g['removed']), 0, 290));
            }
            $out = $g['reply'];     // no "📞 Technical Support: …" line: this IS the support number

            if ($esc !== null || self::promisesEngineer($out) || IspSalesTurn::promisesFollowUp($out)) {
                $this->escalate($tenant, $from, $customerText, $esc, $out);
            }

            // Only a hidden line was written: never send the raw markers.
            return $out !== '' ? $out : ($esc !== null ? self::HANDED_OVER : '');
        } catch (\Throwable $e) {
            report($e);

            return self::takeEscalation(self::withoutSalesMarkers($reply))['reply'];
        }
    }

    /** What the customer reads when the model wrote only the hidden escalation line. */
    public const HANDED_OVER = 'Thank you. I have passed this to our support engineers: one of them will contact you.';

    /** Tell the support engineers (once per customer per 2 hours) and open a ticket where they work. */
    private function escalate(Tenant $tenant, string $from, string $customerText, ?array $esc, string $reply): void
    {
        if (! Cache::add("isp_support_esc:{$tenant->id}:{$from}", 1, now()->addHours(2))) {
            return;
        }
        $text = self::alertText((string) $tenant->name, CallbackNumber::label($tenant, $from), $customerText, $esc, $reply);
        foreach (self::engineers($tenant) as $n) {
            \App\Jobs\NotifyOwner::dispatch($tenant->id, $text, (string) $n);
        }
        $ticket = null;
        try {
            $ticket = app(\App\Services\Isp\UcrmFacts::class)->ticket($tenant, $from, $esc, $customerText);
        } catch (\Throwable $e) {
            report($e);
        }
        BotTrace::log($tenant->id, 'isp', $from, 'isp_support_escalated', mb_substr(($esc['issue'] ?? 'follow-up promised') . ($ticket ? " · ticket {$ticket}" : ''), 0, 290));
    }
}
