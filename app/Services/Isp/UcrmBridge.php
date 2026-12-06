<?php

namespace App\Services\Isp;

use App\Models\Tenant;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * The link between ShopBot and the provider's UCRM / UISP, through the `dishnet-shopbot-bridge` plugin
 * (integrations/ucrm/dishnet-shopbot-bridge). Both sides hold one shared secret; every request either way is
 * signed with it and refused when the signature is wrong or more than 5 minutes old.
 *
 *   ShopBot → plugin   POST {ucrm_bridge_url}  {"action":"lookup","phone":…} | {"action":"ticket",…}
 *   plugin → ShopBot   GET  /api/ucrm-bridge/{tenant}/conversation?phones=…   (the UISP client-page widget)
 *
 * Signature: hex HMAC-SHA256 of "{timestamp}.{payload}" with the secret, where payload is the JSON body
 * (POST) or the query string (GET). Headers: X-ShopBot-Timestamp, X-ShopBot-Signature.
 */
class UcrmBridge
{
    public const MAX_SKEW = 300;

    /** PURE. */
    public static function sign(string $secret, int $ts, string $payload): string
    {
        return hash_hmac('sha256', $ts . '.' . $payload, $secret);
    }

    /** PURE. Is this a fresh request signed with the secret? */
    public static function verify(string $secret, string $ts, string $signature, string $payload, int $now): bool
    {
        if ($secret === '' || ! ctype_digit($ts) || abs($now - (int) $ts) > self::MAX_SKEW || $signature === '') {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $ts, $payload), strtolower($signature));
    }

    public static function url(Tenant $t): string
    {
        return trim((string) $t->setting('ucrm_bridge_url', ''));
    }

    /** The shared secret ('' when none was made). Kept encrypted in the tenant's settings. */
    public static function secret(Tenant $t): string
    {
        $enc = (string) $t->setting('ucrm_bridge_secret', '');
        if ($enc === '') {
            return '';
        }
        try {
            return Crypt::decryptString($enc);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** A new secret (the old one stops working). Returned once, to type into the plugin's settings in UISP. */
    public static function newSecret(Tenant $t): string
    {
        $s = bin2hex(random_bytes(32));
        $t->putSetting('ucrm_bridge_secret', Crypt::encryptString($s));

        return $s;
    }

    public static function configured(Tenant $t): bool
    {
        return self::url($t) !== '' && self::secret($t) !== '';
    }

    /**
     * Ask the plugin. Null when the bridge is not set up, does not answer, or refuses.
     *
     * @return array<string,mixed>|null
     */
    public function call(Tenant $t, array $body): ?array
    {
        if (! self::configured($t)) {
            return null;
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = now()->getTimestamp();
        $r = Http::timeout(20)->withHeaders([
            'X-ShopBot-Timestamp' => (string) $ts,
            'X-ShopBot-Signature' => self::sign(self::secret($t), $ts, (string) $json),
        ])->withBody((string) $json, 'application/json')->post(self::url($t));
        if (! $r->successful()) {
            \App\Support\BotTrace::log($t->id, 'isp', null, 'ucrm_bridge_error', mb_substr(($body['action'] ?? '?') . ' HTTP ' . $r->status() . ' ' . $r->body(), 0, 290));

            return null;
        }
        $d = $r->json();
        if (! is_array($d)) {
            \App\Support\BotTrace::log($t->id, 'isp', null, 'ucrm_bridge_error', mb_substr(($body['action'] ?? '?') . ' not JSON: ' . $r->body(), 0, 290));

            return null;
        }

        return $d;
    }
}
