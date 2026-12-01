<?php

namespace App\Services\Crm;

use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Relationship\IspMemory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Everyone who wrote to the business in the last N days, as a list a person can market to (DishNet, 1 Dec 2026:
 * "if needed we can take all the numbers who sent a message to that number in the last one year").
 *
 * One row per customer: the number to reach them on, their name, where the service is wanted, what they asked
 * about (Starlink / fiber / kit), home or business, when they first and last wrote, their salesperson and stage.
 *
 *   - The number: the chat's own number — unless WhatsApp hides it (a "hidden id", not a phone number): then the
 *     real number WhatsApp gave or the customer typed (profile alt_phone), else none.
 *   - Never listed: the business's own lines and its people's phones (OwnNumbers); anyone who opted out.
 *   - "Marketing consent" says what the customer agreed to. Writing to the business once is not consent
 *     (CustomerProfile::marketingEligible), so a bulk message to "not asked" people is the business's own call.
 */
class MarketingList
{
    public const MAX_DAYS = 730;

    public const HEADER = ['Name', 'WhatsApp number', 'Number from', 'Area', 'Interested in', 'Plan or kit', 'Home or business',
        'First message', 'Last message', 'Messages from them', 'Salesperson', 'Stage', 'Marketing consent', 'Chat id'];

    /** 13-digit numbers that are real phone numbers (country code + national number), not hidden ids. */
    private const THIRTEEN_DIGIT = ['234', '86', '62', '49', '43', '880'];

    /**
     * PURE. Does this chat id look like WhatsApp's hidden id rather than a phone number? (Used when the chat
     * itself was never marked hidden: older chats.) A hidden id is 13–15 digits; real numbers here are 11–12.
     */
    public static function looksHidden(string $digits): bool
    {
        $n = strlen($digits);
        if ($n >= 14) {
            return true;
        }
        if ($n === 13) {
            foreach (self::THIRTEEN_DIGIT as $cc) {
                if (str_starts_with($digits, $cc)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * PURE. The number to reach a customer on, and where it came from.
     *
     * @return array{number:?string,from:string}
     */
    public static function numberFor(string $chatId, ?string $alt, bool $hidden): array
    {
        // The chat's own number whenever WhatsApp shows it: alt_phone can be any other contact number staff typed
        // (Codex on #184). Only a hidden chat takes it — the one number there is to reach them on.
        if (! $hidden && ! self::looksHidden($chatId)) {
            return ['number' => $chatId, 'from' => 'chat'];
        }
        $alt = preg_replace('/\D/', '', (string) $alt) ?? '';
        if (strlen($alt) >= 8) {
            return ['number' => $alt, 'from' => 'given (WhatsApp hides the chat number)'];
        }

        return ['number' => null, 'from' => 'none: WhatsApp hides it (reply in the chat)'];
    }

    /** PURE. What the customer agreed to. */
    public static function consent($optedInAt, $optedOutAt): string
    {
        if ($optedOutAt) {
            return 'opted out';
        }

        return $optedInAt ? 'opted in' : 'not asked';
    }

    /**
     * @return list<array<string,string|int>> newest first
     */
    public function rows(Tenant $t, int $days = 365, bool $reachableOnly = true): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $own = array_flip(OwnNumbers::for($t));
        $agg = DB::table('messages')->where('tenant_id', $t->id)->where('direction', 'in')
            ->where('created_at', '>=', now()->subDays($days))
            ->selectRaw('customer_phone as p, count(*) as n, min(created_at) as first_at, max(created_at) as last_at')
            ->groupBy('customer_phone')->get();

        $chats = [];
        foreach ($agg as $a) {
            $p = preg_replace('/\D/', '', (string) $a->p) ?? '';
            if (strlen($p) < 6 || isset($own[$p])) {
                continue;
            }
            $c = $chats[$p] ?? ['n' => 0, 'first' => (string) $a->first_at, 'last' => (string) $a->last_at];
            $c['n'] += (int) $a->n;
            $c['first'] = min($c['first'], (string) $a->first_at);
            $c['last'] = max($c['last'], (string) $a->last_at);
            $chats[$p] = $c;
        }
        // The authoritative do-not-contact list: an opt-out there counts even when the profile was not stamped (Codex on #184).
        $suppressed = \Illuminate\Support\Facades\Schema::hasTable('comm_suppressions')
            ? array_flip(DB::table('comm_suppressions')->where('tenant_id', $t->id)->where('channel', 'whatsapp')->pluck('address')->map(fn ($a) => (string) $a)->all())
            : [];
        $users = User::where('tenant_id', $t->id)->pluck('name', 'id')->all();
        $staff = OwnNumbers::staffNames($t);

        $byNumber = [];
        foreach (array_chunk(array_keys($chats), 500) as $chunk) {
            $chunk = array_map('strval', $chunk);
            $profiles = CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->whereIn('phone', $chunk)->get()->keyBy(fn ($p) => (string) $p->phone);
            $hiddenChats = [];
            foreach (Conversation::withoutGlobalScopes()->where('tenant_id', $t->id)->whereIn('customer_phone', $chunk)->get(['customer_phone', 'state']) as $cv) {
                $st = is_array($cv->state) ? $cv->state : (json_decode((string) $cv->state, true) ?: []);
                if (! empty($st['wa_hidden'])) {
                    $hiddenChats[(string) $cv->customer_phone] = true;
                }
            }
            foreach ($chunk as $p) {
                $pr = $profiles[$p] ?? null;
                if (($pr && $pr->marketing_opted_out_at) || isset($suppressed[$p])) {
                    continue;
                }
                $hidden = isset($hiddenChats[$p]) || Cache::has('wa_lid:' . $p);
                $num = self::numberFor($p, $pr?->alt_phone, $hidden);
                if ($num['number'] !== null && (isset($own[$num['number']]) || isset($suppressed[$num['number']]))) {
                    continue;
                }
                if ($reachableOnly && $num['number'] === null) {
                    continue;
                }
                $facts = (array) ($pr?->facts ?? []);
                $name = (string) ($pr?->name ?? '');
                $row = [
                    'Name' => CustomerName::acceptable($name, $staff, (string) $t->name) ? $name : '',
                    'WhatsApp number' => $num['number'] !== null ? '+' . $num['number'] : '',
                    'Number from' => $num['from'],
                    'Area' => (string) ($facts[IspMemory::SITE] ?? '') ?: trim(implode(', ', array_filter([(string) $pr?->address, (string) $pr?->city]))),
                    'Interested in' => self::fact($facts, 'service_interest'),
                    'Plan or kit' => self::fact($facts, 'plan_or_kit_interest'),
                    'Home or business' => self::fact($facts, 'home_or_business'),
                    'First message' => substr($chats[$p]['first'], 0, 10),
                    'Last message' => substr($chats[$p]['last'], 0, 10),
                    'Messages from them' => $chats[$p]['n'],
                    'Salesperson' => $pr?->owner_user_id ? (string) ($users[$pr->owner_user_id] ?? '') : '',
                    'Stage' => (string) ($pr?->stage ?? ''),
                    'Marketing consent' => self::consent($pr?->marketing_opted_in_at, $pr?->marketing_opted_out_at),
                    'Chat id' => $p,
                    '_last' => $chats[$p]['last'],
                ];
                // One row per person: a hidden chat whose real number is also a chat of its own is the same customer.
                $key = $num['number'] ?? ('chat:' . $p);
                if (! isset($byNumber[$key]) || $byNumber[$key]['_last'] < $row['_last']) {
                    if (isset($byNumber[$key])) {
                        $row['Messages from them'] += $byNumber[$key]['Messages from them'];
                        $row['First message'] = min($row['First message'], $byNumber[$key]['First message']);
                        $row['Name'] = $row['Name'] !== '' ? $row['Name'] : $byNumber[$key]['Name'];
                    }
                    $byNumber[$key] = $row;
                } else {
                    $byNumber[$key]['Messages from them'] += $row['Messages from them'];
                    $byNumber[$key]['First message'] = min($row['First message'], $byNumber[$key]['First message']);
                }
            }
        }
        usort($byNumber, fn ($a, $b) => strcmp((string) $b['_last'], (string) $a['_last']));

        return array_map(function ($r) {
            unset($r['_last']);

            return $r;
        }, $byNumber);
    }

    /** CSV with a header row (Excel opens it as UTF-8). */
    public static function csv(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, self::HEADER);
        foreach ($rows as $r) {
            fputcsv($fh, array_map(fn ($h) => self::cell($r[$h] ?? '', $h === 'WhatsApp number'), self::HEADER));
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        return $csv;
    }

    /** PURE. A spreadsheet never runs a cell as a formula ("=…", "+…" in a name). The number keeps its "+". */
    public static function cell($v, bool $isNumber = false): string
    {
        $s = (string) $v;
        if ($isNumber && preg_match('/^\+\d+$/', $s)) {
            return $s;
        }
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $s;
        }

        return $s;
    }

    private static function fact(array $facts, string $key): string
    {
        $v = $facts[$key] ?? '';

        return is_scalar($v) ? (string) $v : implode(', ', array_map('strval', (array) $v));
    }
}
