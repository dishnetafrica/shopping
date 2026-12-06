<?php
// PHP 7.4 (the UISP plugin runtime). Pure functions only: no network, no files — tested by qa/ucrm_bridge.php.
declare(strict_types=1);

namespace DishNet\ShopBotBridge;

final class Bridge
{
    const MAX_SKEW = 300;

    /** The phone index: clients per page, most pages (20,000 clients), its age before it is rebuilt on a lookup. */
    const INDEX_PAGE = 100;

    const INDEX_MAX_PAGES = 200;

    const INDEX_MAX_AGE = 1800;

    /** More clients than this with one number: ambiguous without reading them all. */
    const MAX_CANDIDATES = 5;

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

    /** Every phone number on a client, as last-9 digits: contacts[].phone and contacts[].phones[].number. */
    public static function phonesOf(array $client): array
    {
        $out = [];
        foreach ((array) ($client['contacts'] ?? []) as $ct) {
            $nums = [(string) ($ct['phone'] ?? '')];
            foreach ((array) ($ct['phones'] ?? []) as $ph) {
                $nums[] = (string) (is_array($ph) ? ($ph['number'] ?? '') : $ph);
            }
            foreach ($nums as $n) {
                if (($l = self::last9($n)) !== '') {
                    $out[$l] = true;
                }
            }
        }

        return array_map('strval', array_keys($out));       // numeric keys come back as ints
    }

    /**
     * Which client has this number as a contact phone (last 9 digits, exact). Never a partial match.
     *
     * @param array[] $clients UCRM clients (with contacts)
     * @return array{match:string,client:?array} match: one | none | many
     */
    public static function match(array $clients, string $phone): array
    {
        $want = self::last9($phone);
        $found = [];
        if ($want !== '') {
            foreach ($clients as $c) {
                if (in_array($want, self::phonesOf($c), true)) {
                    $found[(int) ($c['id'] ?? 0)] = $c;
                }
            }
        }
        if (count($found) === 1) {
            return ['match' => 'one', 'client' => array_values($found)[0]];
        }

        return ['match' => $found ? 'many' : 'none', 'client' => null];
    }

    /**
     * The phone index of EVERY client (UISP's own client search does not find clients by phone, so it is not used:
     * the Hybrid plugin learned the same). Pages of PAGE clients until a short page; null when a page fails.
     *
     * @param callable $page function(int $limit, int $offset): ?array — one page of GET clients
     * @return array{built:int,complete:bool,clients:int,map:array<string,int[]>}|null
     */
    public static function buildIndex(callable $page, int $now): ?array
    {
        $map = [];
        $n = 0;
        for ($i = 0; $i < self::INDEX_MAX_PAGES; $i++) {
            $rows = $page(self::INDEX_PAGE, $i * self::INDEX_PAGE);
            if (!is_array($rows)) {
                return null;
            }
            foreach ($rows as $c) {
                $id = (int) ($c['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $n++;
                foreach (self::phonesOf($c) as $l) {
                    $map[$l][] = $id;
                }
            }
            if (count($rows) < self::INDEX_PAGE) {
                return ['built' => $now, 'complete' => true, 'clients' => $n, 'map' => $map];
            }
        }

        return ['built' => $now, 'complete' => false, 'clients' => $n, 'map' => $map];
    }

    /**
     * The one client with this number, from the index — each candidate read again from UISP and kept only if the
     * number is still on it, so a stale index can never point at the wrong account.
     *
     * @param callable $getClient function(int $id): ?array — GET clients/{id}
     * @return array{match:string,client:?array} match: one | none | many | error
     */
    public static function resolve(array $index, string $phone, callable $getClient): array
    {
        $want = self::last9($phone);
        if ($want === '') {
            return ['match' => 'none', 'client' => null];
        }
        if (empty($index['complete'])) {
            return ['match' => 'many', 'client' => null];     // not every client was read: cannot be sure
        }
        $ids = array_values(array_unique(array_map('intval', (array) ($index['map'][$want] ?? []))));
        if (count($ids) > self::MAX_CANDIDATES) {
            return ['match' => 'many', 'client' => null];
        }
        $found = [];
        foreach ($ids as $id) {
            $c = $getClient($id);
            if (!is_array($c)) {
                return ['match' => 'error', 'client' => null];
            }
            if (in_array($want, self::phonesOf($c), true)) {
                $found[] = $c;
            }
        }
        if (count($found) === 1) {
            return ['match' => 'one', 'client' => $found[0]];
        }

        return ['match' => $found ? 'many' : 'none', 'client' => null];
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
