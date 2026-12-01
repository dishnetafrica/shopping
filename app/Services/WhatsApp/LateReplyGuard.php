<?php

namespace App\Services\WhatsApp;

use App\Jobs\NotifyOwner;
use App\Models\Tenant;
use App\Models\WhatsappChannel;
use App\Support\BotTrace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A customer's message that reached us late (LateArrival has the rules; DishNet, 1 Dec 2026, 18 hours late).
 *   arrived()        the webhook, for every message: trace it and alert the business when a line is late
 *   answeredByHand() the message job, before the bot answers a late message
 */
class LateReplyGuard
{
    /** At the webhook. Never throws: a message must always be queued. */
    public function arrived(Tenant $t, array $incoming, int $now): void
    {
        try {
            $lateBy = LateArrival::lateBy(isset($incoming['sent_at']) ? (int) $incoming['sent_at'] : null, $now);
            if (! LateArrival::late($lateBy)) {
                return;
            }
            $line = (string) ($incoming['instance'] ?? '');
            BotTrace::log($t->id, (string) ($incoming['trace'] ?? ''), (string) ($incoming['from'] ?? ''), 'wa_arrived_late',
                "{$line}: " . LateArrival::human($lateBy) . ' late');

            $count = "wa_late_in:{$t->id}:{$line}";
            Cache::add($count, 0, now()->addMinutes(LateArrival::COUNT_MINUTES));
            if ((int) Cache::increment($count) < LateArrival::ALERT_AFTER) {
                return;
            }
            if (! Cache::add("wa_late_in_alert:{$t->id}:{$line}", 1, now()->addHours(LateArrival::ALERT_EVERY_HOURS))) {
                return;
            }
            $number = (string) (WhatsappChannel::where('tenant_id', $t->id)->where('instance', $line)->value('number')
                ?: ($line === (string) $t->whatsapp_instance ? $t->whatsapp_number : ''));
            $text = LateArrival::alertText((string) $t->name, $number, $lateBy);
            foreach ($t->ownerAlertNumbers() as $n) {
                NotifyOwner::dispatch($t->id, $text, (string) $n);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** In the job. Did a person answer this customer by hand after they sent the message? */
    public function answeredByHand(int $tenantId, string $phone, int $sentAt): bool
    {
        $outs = DB::table('messages')->where('tenant_id', $tenantId)->where('customer_phone', $phone)->where('direction', 'out')
            ->whereIn('sender', ['human', 'agent'])->where('created_at', '>=', now()->subDays(3))
            ->orderByDesc('id')->limit(30)->get(['sender', 'meta', 'created_at']);

        return LateArrival::answeredSince($outs->map(function ($o) {
            // A reply typed on the phone reaches us through the same late line: use when it was really sent.
            $meta = is_string($o->meta) ? (json_decode($o->meta, true) ?: []) : (array) $o->meta;

            return ['sender' => (string) $o->sender, 'at' => (int) ($meta['sent_at'] ?? strtotime((string) $o->created_at))];
        })->all(), $sentAt);
    }
}
