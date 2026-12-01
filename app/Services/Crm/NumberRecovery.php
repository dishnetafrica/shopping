<?php

namespace App\Services\Crm;

/**
 * PURE. Real phone numbers for chats WhatsApp keys by a hidden id (DishNet, 1 Dec 2026: 362 of 500 customers in
 * the list had only a hidden id — it cannot be called, texted or used outside that WhatsApp chat).
 *
 * WhatsApp often names both sides of a message in the line's own store: the hidden id ("…@lid") and the phone
 * number ("…@s.whatsapp.net"), in key.remoteJid / key.remoteJidAlt / key.senderPn — either way round depending
 * on the version. Every such pair in the line's history is one recovered number.
 */
final class NumberRecovery
{
    /**
     * PURE.
     *
     * @param list<array> $records Evolution findMessages records
     * @return array<string,string> hidden id digits => phone number digits
     */
    public static function pairs(array $records): array
    {
        $out = [];
        foreach ($records as $r) {
            if (! is_array($r)) {
                continue;
            }
            $ids = array_filter([
                (string) ($r['key']['remoteJid'] ?? ''),
                (string) ($r['key']['remoteJidAlt'] ?? ''),
                (string) ($r['key']['senderPn'] ?? ''),
                (string) ($r['key']['senderLid'] ?? ''),
            ]);
            $lid = $pn = '';
            foreach ($ids as $j) {
                if (str_ends_with($j, '@lid')) {
                    $lid = self::digits($j);
                } elseif (str_ends_with($j, '@s.whatsapp.net')) {
                    $pn = self::digits($j);
                }
            }
            if (strlen($lid) >= 6 && strlen($pn) >= 8 && $lid !== $pn) {
                $out[$lid] = $pn;
            }
        }

        return $out;
    }

    private static function digits(string $jid): string
    {
        return preg_replace('/\D/', '', explode('@', $jid)[0]) ?? '';
    }
}
