<?php

namespace App\Console\Commands;

use App\Models\CustomerProfile;
use App\Models\Tenant;
use App\Services\Crm\CustomerName;
use App\Services\Crm\OwnNumbers;
use Illuminate\Console\Command;

/**
 * Names in the customer list that are not names (CustomerName: a salesperson's name, the AI's own instruction,
 * "brother", a hidden id's digits), and customers that are the business's own lines or people (OwnNumbers).
 * Bad names are cleared with --apply (the AI fills a real one when the customer gives it); own numbers are only
 * listed — the customer list and the marketing list leave them out. Dry run unless --apply.
 *
 *   php artisan crm:clean-customers 31
 *   php artisan crm:clean-customers 31 --apply
 */
class CrmCleanCustomersCommand extends Command
{
    protected $signature = 'crm:clean-customers {tenant} {--apply : clear the bad names (default: dry run)}';

    protected $description = 'Clear customer names that are not names; list the business\'s own numbers in the customer list';

    public function handle(): int
    {
        $t = Tenant::find((int) $this->argument('tenant'));
        if (! $t) {
            $this->error('No such business.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $staff = OwnNumbers::staffNames($t);
        $own = array_flip(OwnNumbers::for($t));

        $bad = 0;
        $mine = 0;
        CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->whereNotNull('name')->where('name', '!=', '')
            ->orderBy('id')->chunkById(500, function ($chunk) use (&$bad, $staff, $t, $apply) {
                foreach ($chunk as $p) {
                    if (CustomerName::acceptable((string) $p->name, $staff, (string) $t->name)) {
                        continue;
                    }
                    $bad++;
                    if ($bad <= 40) {
                        $this->line("  #{$p->id} +{$p->phone}: \"" . mb_substr((string) $p->name, 0, 60) . '"');
                    }
                    if ($apply) {
                        $p->name = null;
                        $p->save();
                    }
                }
            });
        foreach (CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->whereIn('phone', array_keys($own))->get() as $p) {
            $mine++;
            $this->line("  own number in the customer list: #{$p->id} +{$p->phone}" . ($p->name ? " (\"{$p->name}\")" : '') . ' — left out of the lists');
        }

        $this->info(($apply ? '' : '[DRY RUN — nothing is written] ') . "{$bad} names that are not names" . ($apply ? ' cleared' : ' would be cleared (run again with --apply)')
            . "; {$mine} of your own numbers in the customer list.");

        return self::SUCCESS;
    }
}
