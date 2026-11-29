<?php

namespace App\Services\WhatsApp;

/**
 * PURE. Is an extra WhatsApp number (a salesperson's line) dead, and what does the business read?
 * (DishNet, 29 Nov 2026: Mecklyne's line had been "missing" from Evolution since Thursday — it no longer existed —
 * and nobody was told. The watchdog only made a silent reconnect attempt, which cannot work on a line that is gone.)
 *
 * Judged on the line's connection state only, never on how many messages it gets: a new salesperson's number is
 * quiet until it is advertised, and quiet is not broken. Anything but "open" for DOWN_MINUTES is down — a line
 * that was re-created waits in "connecting" for its link code, and that is not working either.
 */
final class LineHealth
{
    public const DOWN_MINUTES = 15;

    public const ALERT_EVERY_HOURS = 6;

    /** PURE. Working? */
    public static function up(?string $state): bool
    {
        return $state === 'open';
    }

    /** PURE. Gone from Evolution: it must be created again before it can be linked. */
    public static function missing(?string $state): bool
    {
        return $state === 'missing';
    }

    /** PURE. Down long enough to tell someone (rides out a restart or a brief reconnect). */
    public static function alertDue(int $downSince, int $now): bool
    {
        return $downSince > 0 && $now - $downSince >= self::DOWN_MINUTES * 60;
    }

    /** PURE. What the owner and the line's salesperson read. */
    public static function alertText(string $business, string $number, ?string $owner): string
    {
        $who = trim((string) $owner) !== '' ? trim((string) $owner) . "'s WhatsApp line" : 'WhatsApp line';
        $num = $number !== '' ? ' (+' . ltrim($number, '+') . ')' : '';

        return "\u{26A0}\u{FE0F} *{$business}: {$who}{$num} is not connected.*\n"
            . "Customers who message it get no reply and nobody sees their messages.\n"
            . "Link it again: V3 \u{2192} Settings \u{2192} WhatsApp & bot \u{2192} *New link code*, choose this number, then on that phone: "
            . "WhatsApp \u{2192} Linked devices \u{2192} Link a device \u{2192} Link with phone number instead, and type the code.";
    }
}
