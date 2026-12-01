<?php

namespace App\Services\WhatsApp;

/**
 * PURE. A customer's message that reached ShopBot long after the customer sent it.
 * (DishNet, 1 Dec 2026: the main line passed messages on about 18 hours late, in batches. The bot answered each
 * one within seconds of receiving it — so customers got answers a day late, to "Good morning" and "I am still
 * waiting", sometimes after the team had already answered them on the phone. Nobody was told: the line said
 * "open", and its own store was late too, so wa:delivery-check saw nothing missing.)
 *
 * WhatsApp stamps every message with the time the customer sent it. At the webhook, now minus that time is how
 * late it arrived. LATE_MINUTES or more is late:
 *   - ALERT_AFTER late messages on one line within COUNT_MINUTES → one alert to the business, at most every
 *     ALERT_EVERY_HOURS per line;
 *   - the bot does not answer a late message the team already answered by hand after the customer sent it;
 *   - otherwise its answer starts with an apology for the late reply.
 */
final class LateArrival
{
    public const LATE_MINUTES = 10;

    public const ALERT_AFTER = 2;

    public const COUNT_MINUTES = 30;

    public const ALERT_EVERY_HOURS = 2;

    public const APOLOGY = 'Sorry for our late reply.';

    /** PURE. WhatsApp's time in seconds (numbers, numeric strings, milliseconds, or the {low,high} shape). */
    public static function seconds($v): ?int
    {
        if (is_array($v)) {
            $v = $v['low'] ?? null;
        }
        if (! is_numeric($v)) {
            return null;
        }
        $n = (int) $v;
        if ($n > 20000000000) {
            $n = intdiv($n, 1000);
        }

        return $n > 0 ? $n : null;
    }

    /** PURE. How many seconds after it was sent the message reached us (null: WhatsApp gave no time). */
    public static function lateBy(?int $sentAt, int $now): ?int
    {
        return $sentAt === null ? null : max(0, $now - $sentAt);
    }

    /** PURE. Late enough to matter. */
    public static function late(?int $lateBy): bool
    {
        return $lateBy !== null && $lateBy >= self::LATE_MINUTES * 60;
    }

    /**
     * PURE. Did a person of the team answer this customer by hand after they sent the message? Only a person's
     * reply counts (typed on the phone, or in the panel), never the bot's own.
     *
     * @param list<array{sender:string,at:int}> $outs our messages to this customer, `at` = when it was sent
     */
    public static function answeredSince(array $outs, int $sentAt): bool
    {
        foreach ($outs as $o) {
            if (in_array((string) ($o['sender'] ?? ''), ['human', 'agent'], true) && (int) ($o['at'] ?? 0) > $sentAt) {
                return true;
            }
        }

        return false;
    }

    /** PURE. The bot's answer to a late message starts with an apology (once). */
    public static function apologise(string $reply): string
    {
        $r = ltrim($reply);
        if ($r === '' || stripos($r, 'sorry') === 0) {
            return $reply;
        }

        return self::APOLOGY . "\n\n" . $r;
    }

    /** PURE. "18 hours", "25 minutes". */
    public static function human(int $seconds): string
    {
        return $seconds >= 7200 ? round($seconds / 3600, 1) . ' hours' : max(1, intdiv($seconds, 60)) . ' minutes';
    }

    /** PURE. What the business reads. */
    public static function alertText(string $business, string $number, int $lateBy): string
    {
        $num = $number !== '' ? ' (+' . ltrim($number, '+') . ')' : '';

        return "\u{26A0}\u{FE0F} *{$business}: WhatsApp line{$num} is passing customer messages on late.*\n"
            . 'Messages are reaching ShopBot ' . self::human($lateBy) . " after the customer sent them, so the bot answers late.\n"
            . "Fix: on that phone, WhatsApp \u{2192} Linked devices: log out every device. Then V3 \u{2192} Settings \u{2192} WhatsApp & bot \u{2192} *New link code*, choose this number, and on the phone: Link a device \u{2192} Link with phone number instead, and type the code.";
    }
}
