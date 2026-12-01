<?php

namespace App\Services\Crm;

/**
 * PURE. Is this a customer's name, or something that only looks like one?
 * (DishNet, 1 Dec 2026: the customer list held seven customers called "Justus" — the salesperson they greeted —,
 * one called "their name if stated or clearly inferable, else """ — the AI's own instruction —, others called
 * "brother", "H", or WhatsApp's hidden id digits. A marketing message that opens "Hi brother" or "Hi Justus" to
 * a customer who is not Justus is worse than no name.)
 *
 * Used where a name is written automatically (the AI memory, the WhatsApp history import) and by
 * crm:clean-customers. A name a person typed is never checked or changed.
 */
final class CustomerName
{
    /** Words that are a relation, a greeting or a role — never a person's name on their own. */
    private const GENERIC = [
        'brother', 'brather', 'bro', 'sister', 'sis', 'friend', 'my friend', 'sir', 'madam', 'maam', "ma'am", 'boss', 'dear',
        'uncle', 'aunt', 'auntie', 'mum', 'mom', 'mama', 'dad', 'baba', 'father', 'mother', 'cousin', 'son', 'daughter',
        'wife', 'husband', 'customer', 'client', 'user', 'guest', 'hi', 'hello', 'hey', 'ok', 'okay', 'yes', 'no',
        'thanks', 'thank you', 'admin', 'manager', 'team', 'support', 'sales', 'unnamed', 'unknown', 'none', 'null',
        'name', 'me', 'myself', 'someone', 'anonymous', 'test',
    ];

    /** Text that is the AI describing the field, or saying it has no name. */
    private const PLACEHOLDER = '/inferable|if stated|customer[_ ]name|\belse\b|not (provided|stated|given|known|mentioned)|\bn\/a\b|no name|""/u';

    /**
     * PURE.
     *
     * @param list<string> $staffNames the business's people (a customer greeting "Justus" is not called Justus)
     */
    public static function acceptable(string $name, array $staffNames = [], string $business = ''): bool
    {
        $n = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($n === '' || mb_strlen($n) > 80 || preg_match_all('/\p{L}/u', $n) < 2) {
            return false;                                   // empty, a sentence, digits (a hidden id), "H"
        }
        $low = mb_strtolower($n);
        if (preg_match(self::PLACEHOLDER, $low)) {
            return false;
        }
        $core = trim((string) preg_replace('/^(their|my|our|the|your|his|her|a|dear)\s+/u', '', trim($low, " .,!?:;-'\"")));
        if (in_array($core, self::GENERIC, true)) {
            return false;
        }
        foreach ($staffNames as $s) {
            $s = mb_strtolower(trim((string) $s));
            if ($s === '') {
                continue;
            }
            $first = explode(' ', $s)[0];
            if ($core === $s || (mb_strlen($first) >= 3 && $core === $first)) {
                return false;
            }
        }
        $biz = mb_strtolower(trim($business));

        return ! ($biz !== '' && ($core === $biz || str_contains($core, $biz)));
    }
}
