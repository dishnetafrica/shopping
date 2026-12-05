<?php

namespace App\Services\Isp;

use App\Models\Tenant;

/**
 * The customer's account in the provider's CRM (UCRM / UISP), for the Technical Support line.
 *
 * Step 1 (this file): nothing is connected yet, so the support bot has NO account facts and says the team will
 * check the account. Step 2 (the dishnet-shopbot-bridge UCRM plugin) fills block() with service status, plan,
 * amount owed and last payment — only for the number registered on the client — and ticket() opens a UCRM ticket.
 */
class UcrmFacts
{
    /** Is a bridge configured for this business? */
    public static function configured(Tenant $tenant): bool
    {
        return trim((string) $tenant->setting('ucrm_bridge_url', '')) !== '';
    }

    /** The CUSTOMER ACCOUNT FACTS block for the prompt; '' when there are none. */
    public function block(Tenant $tenant, string $from): string
    {
        return '';
    }

    /** Open a ticket in the CRM for an escalation; its number, or null when none was opened. */
    public function ticket(Tenant $tenant, string $from, ?array $escalation, string $customerText): ?string
    {
        return null;
    }
}
