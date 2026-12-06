<?php

namespace App\Services\Isp;

use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * The customer's account in the provider's CRM (UCRM / UISP), for the Technical support line (DishNet, 5 Dec 2026:
 * "we have to go with CRM facts we have").
 *
 *   block()   CUSTOMER ACCOUNT FACTS for the model: name, services and whether they are active, amount owed,
 *             last payment — only when the chat's own WhatsApp number is a contact number of exactly ONE client
 *             in the CRM (the plugin matches the last 9 digits). A hidden WhatsApp number, no match or more than
 *             one client: no facts at all.
 *   ticket()  a UCRM ticket for an escalation, so the engineers see it where they already work.
 *
 * Read through the dishnet-shopbot-bridge plugin (UcrmBridge). Nothing is ever written to the CRM but a ticket.
 */
class UcrmFacts
{
    public const CACHE_SECONDS = 600;

    public function __construct(private UcrmBridge $bridge) {}

    public static function configured(Tenant $tenant): bool
    {
        return UcrmBridge::configured($tenant);
    }

    /** The CUSTOMER ACCOUNT FACTS block for the prompt; '' when no bridge is set up. */
    public function block(Tenant $tenant, string $from): string
    {
        if (! self::configured($tenant)) {
            return '';
        }
        $phone = CallbackNumber::isHidden($tenant, $from) ? null : (preg_replace('/\D/', '', $from) ?? '');
        if ($phone === null || strlen($phone) < 9) {
            return self::format(['match' => 'hidden']);
        }

        return self::format($this->lookup($tenant, $phone));
    }

    /** @return array<string,mixed> the plugin's answer, or ['match' => 'error'] */
    public function lookup(Tenant $tenant, string $phone): array
    {
        $key = "ucrm_facts:{$tenant->id}:{$phone}";
        if (is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $d = $this->bridge->call($tenant, ['action' => 'lookup', 'phone' => $phone]);
        if (! is_array($d) || empty($d['ok']) || ! in_array($d['match'] ?? '', ['one', 'none', 'many'], true)) {
            return ['match' => 'error'];       // not cached: the next message tries again
        }
        Cache::put($key, $d, self::CACHE_SECONDS);

        return $d;
    }

    /** PURE. What the model is told, from the plugin's answer. */
    public static function format(array $d): string
    {
        $head = "\nCUSTOMER ACCOUNT FACTS";
        switch ($d['match'] ?? 'error') {
            case 'hidden':
                return "{$head}: WhatsApp hides this chat's number, so the account cannot be checked. State nothing about any account; if they need account help, escalate.\n";
            case 'none':
                return "{$head}: no client in our CRM has this WhatsApp number. Do not discuss or confirm any account, even if they give a name or number; if they need account help, escalate.\n";
            case 'many':
                return "{$head}: more than one client in our CRM has this WhatsApp number. Do not state any account facts; if they need account help, escalate.\n";
            case 'one':
                break;
            default:
                return "{$head}: the CRM could not be reached just now. Do not guess; say the team will check their account.\n";
        }
        $c = (array) ($d['client'] ?? []);
        $code = fn ($v) => preg_match('/^[A-Za-z]{3}$/', trim((string) $v)) ? strtoupper(trim((string) $v)) : '';   // "USD", else nothing
        $cur = $code($c['currency'] ?? '');
        $money = fn ($v) => trim($cur . ' ' . number_format((float) $v, 2));
        $lines = [];
        $name = trim((string) ($c['firstName'] ?? ''));
        if ($name !== '') {
            $lines[] = 'Name on the account: ' . mb_substr($name, 0, 40);
        }
        $svc = [];
        foreach (array_slice((array) ($c['services'] ?? []), 0, 6) as $s) {
            $plan = trim((string) ($s['plan'] ?? ''));
            if ($plan !== '') {
                $svc[] = mb_substr($plan, 0, 60) . (! empty($s['active']) ? ' (active)' : ' (not active)');
            }
        }
        $lines[] = 'Services: ' . ($svc ? implode('; ', $svc) : 'none on the account');
        if (array_key_exists('suspended', $c)) {
            $lines[] = ! empty($c['suspended']) ? 'A service on this account is SUSPENDED.' : 'No service on this account is suspended.';
        }
        $owed = (float) ($c['outstanding'] ?? 0);
        $unpaid = (int) ($c['unpaidInvoices'] ?? 0);
        $due = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($c['oldestDue'] ?? ''), $m) ? $m[0] : '';
        $lines[] = $owed > 0.004
            ? 'Amount owed: ' . $money($owed) . ($unpaid > 0 ? " ({$unpaid} unpaid " . ($unpaid === 1 ? 'invoice' : 'invoices') . ($due !== '' ? ", oldest due {$due}" : '') . ')' : '')
            : 'Amount owed: nothing';
        $lp = (array) ($c['lastPayment'] ?? []);
        $lpDate = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($lp['date'] ?? ''), $m) ? $m[0] : '';
        $lines[] = ($lp && $lpDate !== '')
            ? 'Last payment: ' . trim(($code($lp['currency'] ?? '') ?: $cur) . ' ' . number_format((float) ($lp['amount'] ?? 0), 2)) . " on {$lpDate}"
            : 'Last payment: none recorded';

        return "{$head} (from our CRM, for the WhatsApp number of this chat — the only account facts you may state; give only what they ask about):\n- "
            . implode("\n- ", $lines)
            . "\n- Nothing else about the account is known to you. A payment they say they made that is not shown, a dispute, a reconnection or a change to the account: escalate.\n";
    }

    /** Open a ticket in the CRM for an escalation; its number, or null when none was opened. */
    public function ticket(Tenant $tenant, string $from, ?array $escalation, string $customerText): ?string
    {
        if (! self::configured($tenant) || CallbackNumber::isHidden($tenant, $from)) {
            return null;
        }
        $phone = preg_replace('/\D/', '', $from) ?? '';
        $issue = trim((string) ($escalation['issue'] ?? '')) ?: 'Customer needs an engineer';
        $body = implode("\n", array_filter([
            'From the WhatsApp support line, +' . $phone . '.',
            ! empty($escalation['service']) && $escalation['service'] !== 'unknown' ? 'Service: ' . ucfirst((string) $escalation['service']) : null,
            ! empty($escalation['summary']) ? 'Problem: ' . $escalation['summary'] : null,
            ! empty($escalation['tried']) ? 'Already tried: ' . $escalation['tried'] : null,
            'Customer wrote: "' . mb_substr(trim($customerText), 0, 500) . '"',
        ]));
        $d = $this->bridge->call($tenant, ['action' => 'ticket', 'phone' => $phone, 'subject' => mb_substr('WhatsApp: ' . $issue, 0, 120), 'body' => $body]);

        return ! empty($d['ok']) && ! empty($d['ticketId']) ? (string) (int) $d['ticketId'] : null;
    }
}
