<?php

namespace App\Console\Commands;

use App\Jobs\NotifyOwner;
use App\Models\CustomerProfile;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Isp\Winback;
use App\Services\Sales\SalesOwnership;
use App\Services\WhatsApp\EvolutionAdmin;
use App\Services\WhatsApp\EvolutionHistory;
use Illuminate\Console\Command;

/**
 * Win-back list for an Internet-provider business (DishNet, 17 Nov 2026: "how we can reach old numbers as
 * relationship manager so we can chase them").
 *
 * Reads the WhatsApp line's whole history (EvolutionHistory), sorts each past customer with Winback, and —
 * with --apply — gives each one to a salesperson as a lead (their existing salesperson, or the next in turn:
 * SalesOwnership), with what the customer said, a suggested first message and a follow-up date. Each
 * salesperson gets at most --per-day a day, best first, and ONE WhatsApp summary — not one alert per lead.
 *
 * It sends NOTHING to customers. Salespeople message them personally, one at a time, from the inbox: a
 * burst of messages from an unofficial WhatsApp connection to people who have not written for months is
 * how a number gets banned, and a personal message is what wins a customer back.
 *
 * Left out: staff and muted numbers, the old bot's staff-alert receivers (listed so they can be muted),
 * forwarded scams, anyone whose last word was "stop", customers already in an open lead, anyone who wrote
 * to ShopBot in the last 14 days (already being served), and anyone imported before (safe to re-run).
 *
 *   php artisan isp:winback 31                 # dry run: what it would do, nothing written
 *   php artisan isp:winback 31 --apply
 *   php artisan isp:winback 31 --refresh [--apply]   # update the open win-back leads: the number to call (recovered
 *                                                     # by crm:recover-numbers), what kind of customer, the suggested message
 */
class IspWinbackCommand extends Command
{
    protected $signature = 'isp:winback {tenant} {--apply : create the leads and tell each salesperson}
        {--per-day=15 : most follow-ups due per salesperson per day} {--since= : only customers who wrote since this date (YYYY-MM-DD)}
        {--sample=8 : example leads to print}
        {--assign : give win-back leads that have no salesperson to salespeople in turn (with --apply to write)}
        {--refresh : update the open win-back leads: number to call, kind of customer, suggested message (with --apply to write)}
        {--allow-unassigned : create leads even when the business has no salesperson yet}';

    protected $description = 'Internet provider: turn the WhatsApp history into a win-back lead list for salespeople (dry run unless --apply)';

    public function handle(EvolutionAdmin $evo, EvolutionHistory $history, SalesOwnership $owners): int
    {
        $tenant = Tenant::find((int) $this->argument('tenant'));
        if (! $tenant || ! SalesOwnership::enabled($tenant)) {
            $this->error('No such Internet-provider business.');

            return self::FAILURE;
        }
        if ($this->option('assign')) {
            return $this->assign($tenant, $owners, max(1, (int) $this->option('per-day')), (bool) $this->option('apply'));
        }
        if (! $evo->configured() || (string) $tenant->whatsapp_instance === '') {
            $this->error('This business has no Evolution WhatsApp line to read.');

            return self::FAILURE;
        }
        if ($this->option('refresh')) {
            return $this->refresh($tenant, $history, (bool) $this->option('apply'));
        }
        $apply = (bool) $this->option('apply');
        $perDay = max(1, (int) $this->option('per-day'));
        $since = $this->option('since') ? strtotime((string) $this->option('since')) : 0;
        $now = time();
        $this->info(($apply ? '' : '[DRY RUN — nothing is written] ') . "{$tenant->name}: reading the WhatsApp history…");

        $chats = $history->chats((string) $tenant->whatsapp_instance);
        $this->line('  ' . count($chats) . ' conversations');

        $internal = self::digitsList(array_merge(
            (array) $tenant->setting('bot_muted', []),
            User::where('tenant_id', $tenant->id)->pluck('phone')->all(),
            $tenant->ownerAlertNumbers(),
            [(string) $tenant->whatsapp_number],
        ));
        $openLead = array_flip(self::digitsList(Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereIn('status', Lead::OPEN_STATUSES)->pluck('customer_phone')->all()));
        $imported = array_flip(self::digitsList(Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('dedupe_key', 'like', 'winback:%')->pluck('customer_phone')->all()));
        $active = array_flip(self::digitsList(Message::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('direction', 'in')
            ->where('created_at', '>=', now()->subDays(14))->distinct()->pluck('customer_phone')->all()));

        $skip = [];
        $staff = [];
        $picked = [];
        foreach ($chats as $phone => $chat) {
            $phone = (string) $phone;
            $why = match (true) {
                in_array($phone, $internal, true) => 'staff_or_muted',
                isset($imported[$phone]) => 'already_imported',
                isset($openLead[$phone]) => 'open_lead',
                isset($active[$phone]) => 'wrote_in_last_14_days',
                default => null,
            };
            $c = $why === null ? Winback::classify($chat['rows'], $now) : null;
            $why ??= $c['skip'];
            if ($why === null && $since && $c['last_in'] < $since) {
                $why = 'before_since';
            }
            if ($why !== null) {
                $skip[$why] = ($skip[$why] ?? 0) + 1;
                if ($why === 'staff_phone') {
                    $staff[] = $phone;
                }
                continue;
            }
            // WhatsApp hid the number (an @lid chat with none from Evolution). Replies to such a chat DO
            // arrive: live chat, 16 Nov 2026 — our bot asked a hidden-id customer for their area and they
            // answered it within a minute. They can be messaged from the inbox, not called.
            $picked[$phone] = $c + ['name' => (string) ($chat['name'] ?? ''), 'hidden' => ! empty($chat['hidden']),
                'call' => self::callNumber($tenant, $phone, ! empty($chat['hidden']))];
        }

        $bySeg = array_count_values(array_column($picked, 'segment'));
        arsort($bySeg);
        $this->newLine();
        $this->info('To chase: ' . count($picked));
        foreach ($bySeg as $seg => $n) {
            $this->line(sprintf('  %-18s %4d  %s', $seg, $n, Winback::SEGMENTS[$seg] ?? ''));
        }
        $this->line('  of which we never answered their last message: ' . count(array_filter($picked, fn ($c) => $c['unanswered'])));
        $this->line('  of which WhatsApp hides the chat number but we have their number (crm:recover-numbers): ' . count(array_filter($picked, fn ($c) => $c['hidden'] && $c['call'] !== null)));
        $this->line('  of which there is no number to call (message from the inbox only): ' . count(array_filter($picked, fn ($c) => $c['call'] === null)));
        $this->info('Left out:');
        ksort($skip);
        foreach ($skip as $why => $n) {
            $this->line(sprintf('  %-22s %4d', $why, $n));
        }
        if ($staff) {
            $this->warn('These numbers received the old bot\'s STAFF alerts — add them to the muted list so the AI never answers them:');
            $this->line('  ' . implode(', ', $staff));
        }

        uasort($picked, fn ($a, $b) => $b['score'] <=> $a['score']);
        $this->newLine();
        $this->info('Examples (best first):');
        foreach (array_slice($picked, 0, max(0, (int) $this->option('sample')), true) as $phone => $c) {
            $this->line('  ' . ($c['call'] !== null ? "+{$c['call']} " . ($c['hidden'] ? "(WhatsApp chat id {$phone}) " : '') : "[number hidden by WhatsApp, id {$phone}] ") . ($c['name'] !== '' ? "({$c['name']}) " : '') . "— {$c['segment']}, {$c['service']}, score {$c['score']}, last wrote " . date('j M Y', $c['last_in']) . ($c['unanswered'] ? ', UNANSWERED' : ''));
            $this->line('     said: ' . mb_substr($c['summary'], 0, 200));
            $this->line('     first message: ' . Winback::opener($c['segment'], $c['service'], $c['unanswered'], $c['name'], '<salesperson>', (string) $tenant->name));
        }

        if (! $apply) {
            $this->newLine();
            $this->comment('Nothing was written. Run again with --apply to create the leads and tell each salesperson.');

            return self::SUCCESS;
        }

        // Live, 17 Nov 2026: --apply ran before any salesperson existed, and all 337 leads were left with no
        // one to chase them. Refuse unless that is what the owner wants (--assign fixes it afterwards).
        if (! $owners->salespeople($tenant) && ! $this->option('allow-unassigned')) {
            $this->error('This business has no salesperson with a WhatsApp number yet, so every lead would be unassigned.');
            $this->line('Add them first (V3 → Team → Add staff, role Sales, with their WhatsApp number), or pass --allow-unassigned.');

            return self::FAILURE;
        }

        // Owner first (their existing salesperson, or the next in turn), then the follow-up days per owner.
        $owner = [];
        foreach ($picked as $phone => $c) {
            $owner[$phone] = $owners->ownerForEnquiry($tenant, (string) $phone, $c['name'] !== '' ? $c['name'] : null);
        }
        $plan = [];
        foreach ($picked as $phone => $c) {
            $plan[(string) $phone] = ['owner' => (int) ($owner[$phone]?->id ?? 0), 'score' => $c['score']];
        }
        $days = Winback::schedule($plan, $perDay);
        $start = now()->startOfDay()->setTime(9, 0);
        $perOwner = [];
        $made = 0;
        foreach ($picked as $phone => $c) {
            $phone = (string) $phone;
            $u = $owner[$phone];
            $label = Winback::SEGMENTS[$c['segment']] ?? $c['segment'];
            $opener = Winback::opener($c['segment'], $c['service'], $c['unanswered'], $c['name'], $u?->name ?: 'your salesperson', (string) $tenant->name);
            Lead::create([
                'tenant_id'        => $tenant->id,
                'customer_phone'   => $phone,
                'customer_name'    => $c['name'] !== '' ? mb_substr($c['name'], 0, 120) : null,
                'intent'           => 'lead',
                'interest'         => ['starlink' => 'Starlink', 'fiber' => 'Fiber', 'both' => 'Starlink + Fiber'][$c['service']] ?? 'Internet',
                'dedupe_key'       => 'winback:' . $phone,
                'lead_score'       => $c['score'],
                'message'          => $c['summary'],
                'notes'            => self::notes($c, $opener),
                'source'           => 'winback',
                // A hidden number gets its own tag: the legacy Leads page (frozen V2) shows the tag beside the
                // lead but still offers call / wa.me links built from the digits, which do not reach this customer.
                'tag'              => self::tag($c),
                'status'           => $u ? 'assigned' : 'new',
                'owner_user_id'    => $u?->id,
                'assigned_to'      => $u ? (preg_replace('/\D/', '', (string) $u->phone) ?: null) : null,
                'next_followup_at' => $start->copy()->addDays($days[$phone] ?? 0),
            ]);
            $made++;
            $k = $u ? (string) $u->id : '';
            $perOwner[$k]['user'] = $u;
            $perOwner[$k]['seg'][$c['segment']] = ($perOwner[$k]['seg'][$c['segment']] ?? 0) + 1;
            $perOwner[$k]['n'] = ($perOwner[$k]['n'] ?? 0) + 1;
        }

        foreach ($perOwner as $k => $o) {
            $segTxt = implode(', ', array_map(fn ($s, $n) => "{$n} {$s}", array_keys($o['seg']), $o['seg']));
            $text = "\u{1F4CB} *Win-back list* — {$o['n']} past customers to contact ({$segTxt}).\n"
                . "They are in your Leads (source: winback), best first, at most {$perDay} due each day. Each one has what the customer said and a suggested first message.\n"
                . 'Message each customer personally from the ShopBot inbox, one at a time — and offer them a quotation.';
            $to = $o['user'] && preg_replace('/\D/', '', (string) $o['user']->phone) !== '' ? [preg_replace('/\D/', '', (string) $o['user']->phone)] : $tenant->ownerAlertNumbers();
            foreach ($to as $n) {
                NotifyOwner::dispatch($tenant->id, $k === '' ? str_replace('your Leads', 'Leads (no salesperson yet: please assign)', $text) : $text, (string) $n);
            }
            $this->line('  ' . ($o['user']?->name ?? 'unassigned') . ": {$o['n']} leads");
        }
        $this->info("Created {$made} win-back leads.");

        return self::SUCCESS;
    }

    /**
     * Win-back leads that have no salesperson (created before any existed) go to salespeople in turn,
     * through SalesOwnership, with the salesperson's name put into the suggested first message, their
     * follow-up dates re-spread (best first, at most $perDay a day each) and one summary per salesperson.
     * Leads that already have a salesperson, or are closed, are not touched. Dry run unless $apply.
     */
    private function assign(Tenant $tenant, SalesOwnership $owners, int $perDay, bool $apply): int
    {
        if (! $owners->salespeople($tenant)) {
            $this->error('No salesperson with a WhatsApp number yet. Add them first: V3 → Team → Add staff, role Sales, with their WhatsApp number.');

            return self::FAILURE;
        }
        $leads = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('dedupe_key', 'like', 'winback:%')
            ->whereNull('owner_user_id')->whereIn('status', Lead::OPEN_STATUSES)->orderByDesc('lead_score')->orderBy('id')->get();
        $this->info(($apply ? '' : '[DRY RUN — nothing is written] ') . "{$tenant->name}: {$leads->count()} win-back leads without a salesperson.");
        if ($leads->isEmpty()) {
            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line('Salespeople who will share them in turn: ' . implode(', ', array_map(fn ($u) => $u->name, $owners->salespeople($tenant))));
            $this->comment('Run again with --assign --apply to give them out.');

            return self::SUCCESS;
        }

        $owner = [];
        foreach ($leads as $l) {
            $owner[$l->id] = $owners->ownerForEnquiry($tenant, (string) $l->customer_phone, $l->customer_name ?: null);
        }
        $plan = [];
        foreach ($leads as $l) {
            $plan[(string) $l->id] = ['owner' => (int) ($owner[$l->id]?->id ?? 0), 'score' => (int) $l->lead_score];
        }
        $days = Winback::schedule($plan, $perDay);
        $start = now()->startOfDay()->setTime(9, 0);
        $perOwner = [];
        foreach ($leads as $l) {
            $u = $owner[$l->id];
            if (! $u) {
                continue;
            }
            $l->update([
                'owner_user_id'    => $u->id,
                'assigned_to'      => preg_replace('/\D/', '', (string) $u->phone) ?: null,
                // only a new lead becomes "assigned": one a manager already moved on keeps its progress (Codex, #164)
                'status'           => $l->status === 'new' ? 'assigned' : $l->status,
                // the first message was written before anyone owned the lead: "this is your salesperson from …"
                'notes'            => str_replace('this is your salesperson from', 'this is ' . $u->name . ' from', (string) $l->notes),
                'next_followup_at' => $start->copy()->addDays($days[(string) $l->id] ?? 0),
            ]);
            $perOwner[$u->id]['user'] = $u;
            $perOwner[$u->id]['n'] = ($perOwner[$u->id]['n'] ?? 0) + 1;
        }
        foreach ($perOwner as $o) {
            NotifyOwner::dispatch($tenant->id, "\u{1F4CB} *Win-back list* — {$o['n']} past customers are now yours to contact.\n"
                . "They are in your Leads (source: winback), best first, at most {$perDay} due each day. Each one has what the customer said and a suggested first message.\n"
                . 'Message each customer personally from the ShopBot inbox, one at a time — and offer them a quotation.', preg_replace('/\D/', '', (string) $o['user']->phone));
            $this->line("  {$o['user']->name}: {$o['n']} leads");
        }
        $this->info('Assigned ' . array_sum(array_column($perOwner, 'n')) . ' win-back leads.');

        return self::SUCCESS;
    }

    /**
     * The open win-back leads brought up to date (1 Dec 2026): the phone number to call, recovered from the
     * WhatsApp history for customers WhatsApp hides (crm:recover-numbers) — the leads still said "cannot be
     * called" —, the kind of customer with the current rules (an existing customer moving their service, no
     * coverage where they are, a large setup), and the suggested first message to match. Owner, status and
     * follow-up date are kept. Dry run unless $apply.
     */
    private function refresh(Tenant $tenant, EvolutionHistory $history, bool $apply): int
    {
        $leads = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('dedupe_key', 'like', 'winback:%')
            ->whereIn('status', Lead::OPEN_STATUSES)->orderByDesc('lead_score')->orderBy('id')->get();
        $this->info(($apply ? '' : '[DRY RUN — nothing is written] ') . "{$tenant->name}: {$leads->count()} open win-back leads; reading the WhatsApp history…");
        $chats = $history->chats((string) $tenant->whatsapp_instance);
        $now = time();
        $numbers = 0;
        $moved = [];
        $shown = 0;
        foreach ($leads as $l) {
            $phone = preg_replace('/\D/', '', (string) $l->customer_phone) ?? '';
            $chat = $chats[$phone] ?? null;
            $hidden = $chat ? ! empty($chat['hidden']) : str_contains((string) $l->tag, 'number hidden');
            $c = $chat ? Winback::classify($chat['rows'], $now) : null;
            if (! $c || $c['skip'] !== null || $c['segment'] === null) {
                $c = null;                                  // the history no longer reads as a lead: keep what the lead says
            }
            $old = preg_match('/^WIN-BACK · (.+?) · last wrote/u', (string) $l->notes, $m) ? $m[1] : '';
            $oldSeg = (string) (array_search($old, Winback::SEGMENTS, true) ?: '');
            $call = self::callNumber($tenant, $phone, $hidden);
            $gotNumber = $hidden && $call !== null && str_contains((string) $l->tag, 'number hidden');
            $newSeg = $c['segment'] ?? $oldSeg;
            if (! $gotNumber && $newSeg === $oldSeg) {
                continue;
            }
            $numbers += $gotNumber ? 1 : 0;
            if ($newSeg !== $oldSeg && $oldSeg !== '') {
                $moved["{$oldSeg} → {$newSeg}"] = ($moved["{$oldSeg} → {$newSeg}"] ?? 0) + 1;
            }
            if ($shown < 8 && $newSeg !== $oldSeg) {
                $shown++;
                $this->line("  #{$l->id} " . ($call !== null ? "+{$call}" : "[hidden id {$phone}]") . ": {$oldSeg} → {$newSeg} · " . mb_substr((string) ($c['summary'] ?? $l->message), 0, 140));
            }
            if (! $apply) {
                continue;
            }
            $owner = $l->owner_user_id ? User::where('tenant_id', $tenant->id)->find($l->owner_user_id) : null;
            if ($c) {
                $c += ['name' => (string) ($chat['name'] ?? $l->customer_name ?? ''), 'hidden' => $hidden, 'call' => $call];
                $l->update([
                    'notes'      => self::notes($c, Winback::opener($c['segment'], $c['service'], $c['unanswered'], $c['name'], $owner?->name ?: 'your salesperson', (string) $tenant->name)),
                    'tag'        => self::tag($c),
                    'lead_score' => $c['score'],
                    'message'    => $c['summary'],
                ]);
            } else {
                // No history to re-read: only the number line and tag change.
                $l->update([
                    'notes' => (string) preg_replace("/\nWhatsApp hides this customer's phone number:[^\n]*/u", "\n" . self::numberLine(true, $call), (string) $l->notes),
                    'tag'   => self::tag(['hidden' => true, 'call' => $call]),
                ]);
            }
        }
        $this->info(($apply ? 'Updated: ' : 'Would update: ') . "{$numbers} leads now have a number to call" . ($moved ? '; kind of customer changed: ' . implode(', ', array_map(fn ($k, $n) => "{$n} {$k}", array_keys($moved), $moved)) : '') . '.');
        if (! $apply) {
            $this->comment('Run again with --refresh --apply to update them.');
        }

        return self::SUCCESS;
    }

    /** The number to call: the chat's own, or for a chat WhatsApp hides, the real number we found or were given. */
    private static function callNumber(Tenant $tenant, string $phone, bool $hidden): ?string
    {
        if (! $hidden) {
            return $phone;
        }
        $alt = preg_replace('/\D/', '', (string) CustomerProfile::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('phone', $phone)->value('alt_phone')) ?? '';

        return strlen($alt) >= 8 ? $alt : null;
    }

    private static function numberLine(bool $hidden, ?string $call): string
    {
        if (! $hidden) {
            return '';
        }

        return $call !== null
            ? "WhatsApp hides this customer's chat number. Their phone number is +{$call} (from the WhatsApp history): call them, or message them from the ShopBot inbox."
            : "WhatsApp hides this customer's phone number: message them from the ShopBot inbox (they cannot be called) and ask for a number to call.";
    }

    /** What the lead card says. */
    private static function notes(array $c, string $opener): string
    {
        $label = Winback::SEGMENTS[$c['segment']] ?? $c['segment'];
        $line = self::numberLine((bool) $c['hidden'], $c['call'] ?? null);

        return "WIN-BACK · {$label} · last wrote " . date('j M Y', $c['last_in']) . ($c['unanswered'] ? ' · WE NEVER ANSWERED' : '')
            . ($line !== '' ? "\n{$line}" : '')
            . "\nRead the chat first, then edit this suggested first message and send it yourself from the inbox:\n{$opener}";
    }

    /**
     * A chat WhatsApp hides keeps a warning tag: the frozen V2 Leads page builds its Call and WhatsApp links from
     * the chat id, which reach nobody. With a recovered number the tag carries it (Codex on #185); the column holds 60.
     */
    private static function tag(array $c): string
    {
        if (empty($c['hidden'])) {
            return 'winback';
        }

        return ($c['call'] ?? null) === null ? 'winback · number hidden: use inbox' : 'winback · chat id hidden: call +' . $c['call'];
    }

    private static function digitsList(array $list): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($p) => preg_replace('/\D/', '', (string) $p) ?? '', $list))));
    }
}
