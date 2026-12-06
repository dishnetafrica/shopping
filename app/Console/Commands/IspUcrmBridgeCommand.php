<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Isp\UcrmBridge;
use App\Services\Isp\UcrmFacts;
use Illuminate\Console\Command;

/**
 * Set up and check the link to UCRM / UISP through the dishnet-shopbot-bridge plugin (UcrmBridge).
 *
 *   php artisan isp:ucrm-bridge 31                               where it stands
 *   php artisan isp:ucrm-bridge 31 --url=https://…/public.php    the plugin's Public URL (from UISP → Plugins)
 *   php artisan isp:ucrm-bridge 31 --new-secret                  a new shared secret: type it into the plugin's settings
 *   php artisan isp:ucrm-bridge 31 --check=211926000111          what the support bot would be told for that number
 */
class IspUcrmBridgeCommand extends Command
{
    protected $signature = 'isp:ucrm-bridge {tenant} {--url= : the plugin Public URL} {--new-secret : make a new shared secret (the old one stops working)} {--check= : a WhatsApp number to look up}';

    protected $description = 'Connect the support bot to UCRM/UISP (dishnet-shopbot-bridge plugin)';

    public function handle(UcrmFacts $facts): int
    {
        $t = Tenant::find((int) $this->argument('tenant'));
        if (! $t) {
            $this->error('No such business.');

            return self::FAILURE;
        }
        if (($url = trim((string) $this->option('url'))) !== '') {
            if (! preg_match('#^https://[^\s]+$#i', $url)) {
                $this->error('The URL must start with https:// (the plugin Public URL shown in UISP → Settings → Plugins).');

                return self::FAILURE;
            }
            $t->putSetting('ucrm_bridge_url', $url);
            $this->info('Plugin URL saved.');
        }
        if ($this->option('new-secret')) {
            $s = UcrmBridge::newSecret($t);
            $this->warn('New shared secret (shown once; type it into UISP → Plugins → dishnet-shopbot-bridge → Shared secret, then Save):');
            $this->line($s);
        }
        $this->line('Plugin URL:    ' . (UcrmBridge::url($t) ?: '(not set)'));
        $this->line('Shared secret: ' . (UcrmBridge::secret($t) !== '' ? 'set' : '(not set: use --new-secret)'));
        $this->line('Widget calls:  ' . rtrim((string) config('app.url'), '/') . '/api/ucrm-bridge/' . $t->id . '/conversation');

        if (($n = preg_replace('/\D/', '', (string) $this->option('check')) ?? '') !== '') {
            if (! UcrmBridge::configured($t)) {
                $this->error('Set the URL and the secret first.');

                return self::FAILURE;
            }
            \Illuminate\Support\Facades\Cache::forget("ucrm_facts:{$t->id}:{$n}");
            $d = $facts->lookup($t, $n);
            $this->line('Match: ' . ($d['match'] ?? '?'));
            $this->line(UcrmFacts::format($d));

            return ($d['match'] ?? 'error') === 'error' ? self::FAILURE : self::SUCCESS;
        }

        return self::SUCCESS;
    }
}
