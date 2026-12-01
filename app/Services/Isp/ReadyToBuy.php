<?php

namespace App\Services\Isp;

/**
 * PURE. A customer who has said yes and is giving their details to buy (DishNet, 1 Dec 2026: Gatkuoth said "Yeah"
 * to Starlink, gave his name, number, place, date and payment — the bot said "I will now hand you over to our
 * sales team… they will reach out to you shortly", and nobody was told: no alert, no salesperson).
 *
 *   askedForDetails()  our last message asked for what a sale needs (two or more of: name, phone number,
 *                      installation date, payment method, location)
 *   gives()            what they wrote since is an answer, not a no
 *   requestedDate()    an installation date they asked for ("1st December", "today", "tomorrow"), to flag one
 *                      that is today or already past — installation needs a survey and scheduling
 */
final class ReadyToBuy
{
    private const ASKS = [
        'name'     => '/\b(?:full |your )?name\b/u',
        'phone'    => '/\b(?:phone|contact|mobile|whatsapp) number\b/u',
        'date'     => '/\b(?:installation|preferred|convenient) (?:date|day|time)|\bdate and time\b|\bwhen (?:would you like|do you want|can we) (?:the )?install/u',
        'payment'  => '/\bpayment (?:method|option)|\bhow (?:would|will) you (?:like to )?pay\b|\b(?:cash|bank transfer|mobile money)\b.{0,40}\b(?:or|card)\b/u',
        'location' => '/\b(?:exact |your )?(?:location|address)\b|\bwhere (?:exactly )?(?:are you|is the site)\b/u',
    ];

    /** Their first answer turns it down ("No", "No thanks", "Maybe later", "I'll think about it"…) — Codex on #186. */
    private const DECLINE_FIRST = '/^(?:no(?:pe)?(?:[\s,.!]+(?:thanks?|thank you|sorry|not now|not yet|i\'?m good))*[\s.!]*$|no,? thanks?\b|no,? thank you|not (?:now|yet|today|interested|ready)|maybe (?:later|another time|next)|later\b|i(?:\'ll| will| would| need to) (?:think|consider|let you know)|let me (?:think|check|consult|discuss)|i(?:\'m| am) not (?:ready|sure|interested)|too expensive|i changed my mind|cancel|stop\b|i don\'?t (?:want|need))/u';

    /** Anywhere in what they wrote: they do not want it after all. */
    private const DECLINE_ANY = '/\b(not interested|changed my mind|cancel(?:led)? (?:it|the order|my order)|i don\'?t want (?:it|to)|no,? thanks|no,? thank you)\b/u';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /** PURE. Did our message ask for the details of a sale? */
    public static function askedForDetails(string $ourMessage): bool
    {
        $m = mb_strtolower($ourMessage);
        $n = 0;
        foreach (self::ASKS as $rx) {
            $n += preg_match($rx, $m) ? 1 : 0;
        }

        return $n >= 2;
    }

    /**
     * PURE. Their messages since our ask are an answer: something of their own, and not a no.
     *
     * @param list<string> $texts
     */
    public static function gives(array $texts): bool
    {
        $texts = array_values(array_filter(array_map(fn ($t) => trim((string) $t), $texts), fn ($t) => $t !== ''));
        if (! $texts) {
            return false;
        }
        if (preg_match(self::DECLINE_FIRST, mb_strtolower($texts[0])) || preg_match(self::DECLINE_ANY, mb_strtolower(implode(' ', $texts)))) {
            return false;
        }

        return (bool) preg_match('/[\p{L}\d]{3,}/u', implode(' ', $texts));
    }

    /**
     * PURE. The installation day they asked for, as Y-m-d in the business's time, or null.
     *
     * @param list<string> $texts
     */
    public static function requestedDate(array $texts, \DateTimeImmutable $now): ?string
    {
        $t = mb_strtolower(implode(' ', $texts));
        if (preg_match('/\b(today|now|immediately|this (?:morning|afternoon|evening))\b/u', $t)) {
            return $now->format('Y-m-d');
        }
        if (preg_match('/\btomorrow\b/u', $t)) {
            return $now->modify('+1 day')->format('Y-m-d');
        }
        $mon = implode('|', array_keys(self::MONTHS));
        if (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?(' . $mon . ')[a-z]*\b/u', $t, $m)
            || (preg_match('/\b(' . $mon . ')[a-z]*\s+(\d{1,2})(?:st|nd|rd|th)?\b/u', $t, $m2) && ($m = [0, $m2[2], $m2[1]]))) {
            $day = (int) $m[1];
            $month = self::MONTHS[substr($m[2], 0, 3)];
            if ($day < 1 || $day > 31) {
                return null;
            }
            $year = (int) $now->format('Y');
            // "5 January" asked in December is next year's.
            if ($month < (int) $now->format('n') - 6) {
                $year++;
            }

            return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
        }

        return null;
    }

    /** PURE. Too soon to promise: today or already past. */
    public static function tooSoon(?string $date, \DateTimeImmutable $now): bool
    {
        return $date !== null && $date <= $now->format('Y-m-d');
    }
}
