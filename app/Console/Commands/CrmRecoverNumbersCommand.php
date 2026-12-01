<?php

namespace App\Console\Commands;

use App\Models\CustomerProfile;
use App\Models\Tenant;
use App\Models\WhatsappChannel;
use App\Services\Crm\NumberRecovery;
use App\Services\Isp\CallbackNumber;
use App\Services\WhatsApp\EvolutionAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Find the real phone number of customers WhatsApp shows only by a hidden id, from the lines' own message
 * history (NumberRecovery), and save it as the customer's callable number (profile alt_phone) — only where the
 * profile has none, so a number staff or the customer gave is never replaced. Dry run unless --apply.
 *
 *   php artisan crm:recover-numbers 31            what would be saved
 *   php artisan crm:recover-numbers 31 --apply
 */
class CrmRecoverNumbersCommand extends Command
{
    protected $signature = 'crm:recover-numbers {tenant} {--pages=400 : most pages of 500 messages to read per line} {--apply : save (default: dry run)}';

    protected $description = 'Recover real phone numbers for hidden-id WhatsApp customers from the line history';

    public function handle(EvolutionAdmin $evo): int
    {
        $t = Tenant::find((int) $this->argument('tenant'));
        if (! $t || ! $evo->configured()) {
            $this->error('No such business, or WhatsApp (Evolution) is not configured.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $lines = array_values(array_unique(array_filter(array_merge([(string) $t->whatsapp_instance],
            WhatsappChannel::where('tenant_id', $t->id)->where('active', true)->where('driver', 'evolution')->pluck('instance')->all()))));

        $pairs = [];
        foreach ($lines as $line) {
            if ($evo->state($line) === 'missing') {
                $this->line("  {$line}: not on WhatsApp (missing), skipped");
                continue;
            }
            $seen = [];
            $read = 0;
            for ($page = 1; $page <= (int) $this->option('pages'); $page++) {
                $recs = $evo->findMessages($line, $page, 500);
                $new = array_filter($recs, fn ($r) => ! isset($seen[(string) ($r['key']['id'] ?? '')]));
                foreach ($recs as $r) {
                    $seen[(string) ($r['key']['id'] ?? '')] = true;
                }
                $read += count($new);
                $pairs += NumberRecovery::pairs(array_values($new));
                if (count($recs) < 500 || ! $new) {
                    break;
                }
            }
            $this->line("  {$line}: {$read} messages read");
        }

        $known = 0;
        $saved = 0;
        $hasNumber = 0;
        foreach ($pairs as $lid => $pn) {
            $lid = (string) $lid;
            $isCustomer = CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->where('phone', $lid)->exists()
                || DB::table('messages')->where('tenant_id', $t->id)->where('customer_phone', $lid)->exists();
            if (! $isCustomer) {
                continue;
            }
            $known++;
            $alt = (string) CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->where('phone', $lid)->value('alt_phone');
            if (strlen(preg_replace('/\D/', '', $alt) ?? '') >= 8) {
                $hasNumber++;
                continue;
            }
            if ($apply) {
                CallbackNumber::markHiddenId($lid);
                $saved += CallbackNumber::remember($t, $lid, (string) $pn, 'whatsapp_history') ? 1 : 0;
            } else {
                $saved++;
                if ($saved <= 10) {
                    $this->line("    hidden id {$lid} → +{$pn}");
                }
            }
        }

        $this->info(($apply ? '' : '[DRY RUN — nothing is written] ') . count($pairs) . ' hidden ids with a real number in the history; '
            . "{$known} are your customers: {$hasNumber} already had a number, " . ($apply ? "{$saved} saved." : "{$saved} would be saved (run again with --apply)."));

        return self::SUCCESS;
    }
}
