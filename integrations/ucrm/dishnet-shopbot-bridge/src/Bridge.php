<?php
// PHP 7.4 (the UISP plugin runtime). Pure functions only: no network, no files — tested by qa/ucrm_bridge.php.
declare(strict_types=1);

namespace DishNet\ShopBotBridge;

final class Bridge
{
    const MAX_SKEW = 300;

    /** Client search: results per page, and the most pages read before a number counts as ambiguous. */
    const SEARCH_PAGE = 50;

    const SEARCH_PAGES = 4;

    /** Hex HMAC-SHA256 of "{timestamp}.{payload}" — the same on both sides (ShopBot: App\Services\Isp\UcrmBridge). */
    public static function sign(string $secret, int $ts, string $payload): string
    {
        return hash_hmac('sha256', $ts . '.' . $payload, $secret);
    }

    public static function verify(string $secret, string $ts, string $signature, string $payload, int $now): bool
    {
        if ($secret === '' || !ctype_digit($ts) || abs($now - (int) $ts) > self::MAX_SKEW || $signature === '') {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $ts, $payload), strtolower($signature));
    }

    public static function digits(string $s): string
    {
        return (string) preg_replace('/\D/', '', $s);
    }

    /** The last 9 digits ('' when fewer): "+211 926 000 111" and "0926000111" are the same number. */
    public static function last9(string $s): string
    {
        $d = self::digits($s);

        return strlen($d) >= 9 ? substr($d, -9) : '';
    }

    /**
     * Which client has this number as a contact phone (last 9 digits, exact). Never a partial match.
     *
     * @param array[] $clients UCRM clients (with contacts[].phone)
     * @return array{match:string,client:?array} match: one | none | many
     */
    public static function match(array $clients, string $phone): array
    {
        $want = self::last9($phone);
        $found = [];
        if ($want !== '') {
            foreach ($clients as $c) {
                foreach ((array) ($c['contacts'] ?? []) as $ct) {
                    if (self::last9((string) ($ct['phone'] ?? '')) === $want) {
                        $found[(int) ($c['id'] ?? 0)] = $c;
                        break;
                    }
                }
            }
        }
        if (count($found) === 1) {
            return ['match' => 'one', 'client' => array_values($found)[0]];
        }

        return ['match' => $found ? 'many' : 'none', 'client' => null];
    }

    /**
     * Search every page of clients, then match. A second client with the number on a later page makes it ambiguous
     * (Codex on #189); more than SEARCH_PAGES full pages is too many to be sure, so it counts as "many".
     *
     * @param callable $page function(int $limit, int $offset): ?array — one page of the UCRM client search
     * @return array{match:string,client:?array} match: one | none | many | error
     */
    public static function find(callable $page, string $phone): array
    {
        $clients = [];
        for ($i = 0; $i < self::SEARCH_PAGES; $i++) {
            $rows = $page(self::SEARCH_PAGE, $i * self::SEARCH_PAGE);
            if (!is_array($rows)) {
                return ['match' => 'error', 'client' => null];
            }
            $clients = array_merge($clients, $rows);
            if (count($rows) < self::SEARCH_PAGE) {
                return self::match($clients, $phone);
            }
        }

        return ['match' => 'many', 'client' => null];
    }

    /**
     * The few facts ShopBot may state to that client. Status codes are not trusted beyond 1 = active (UISP
     * versions number the others differently); suspension comes from the client's own hasSuspendedService.
     */
    public static function facts(array $client, array $services, array $invoices, array $payments): array
    {
        $name = trim((string) ($client['firstName'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($client['companyName'] ?? ''));
        }
        $svc = [];
        foreach ($services as $s) {
            $plan = trim((string) ($s['servicePlanName'] ?? '')) ?: trim((string) ($s['name'] ?? ''));
            if ($plan !== '') {
                $svc[] = ['plan' => $plan, 'active' => (int) ($s['status'] ?? -1) === 1];
            }
        }
        $unpaid = 0;
        $oldest = '';
        foreach ($invoices as $i) {
            if ((float) ($i['amountToPay'] ?? 0) > 0.004) {
                $unpaid++;
                $due = substr((string) ($i['dueDate'] ?? ''), 0, 10);
                if ($due !== '' && ($oldest === '' || $due < $oldest)) {
                    $oldest = $due;
                }
            }
        }
        $last = null;
        foreach ($payments as $p) {
            $at = (string) ($p['createdDate'] ?? '');
            if ($at !== '' && ($last === null || $at > (string) $last['createdDate'])) {
                $last = $p;
            }
        }
        $out = [
            'firstName' => $name,
            'services' => array_slice($svc, 0, 6),
            'outstanding' => round((float) ($client['accountOutstanding'] ?? 0), 2),
            'currency' => (string) ($client['currencyCode'] ?? ''),
            'unpaidInvoices' => $unpaid,
            'oldestDue' => $oldest,
            'lastPayment' => $last === null ? null : [
                'amount' => round((float) ($last['amount'] ?? 0), 2),
                'currency' => (string) ($last['currencyCode'] ?? ($client['currencyCode'] ?? '')),
                'date' => substr((string) $last['createdDate'], 0, 10),
            ],
        ];
        if (array_key_exists('hasSuspendedService', $client)) {
            $out['suspended'] = (bool) $client['hasSuspendedService'];
        }

        return $out;
    }

    /** May this UISP user see the widget? An administrator with access to clients, never a client. */
    public static function isAdmin(?array $user): bool
    {
        if (!$user || !empty($user['isClient'])) {
            return false;
        }

        return in_array((string) ($user['permissions']['clients/clients'] ?? ''), ['view', 'edit'], true);
    }

    /** The ticket UCRM is asked to create (admin-only activity: the customer is not emailed). */
    public static function ticket(int $clientId, string $subject, string $body): array
    {
        return [
            'subject' => mb_substr(trim($subject) !== '' ? trim($subject) : 'WhatsApp support', 0, 120),
            'clientId' => $clientId,
            'public' => false,
            'activity' => [['public' => false, 'comment' => ['body' => mb_substr($body, 0, 4000)]]],
        ];
    }
}
