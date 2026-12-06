<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\WhatsappChannel;
use App\Services\Isp\UcrmBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The UISP client-page widget of the dishnet-shopbot-bridge plugin: that client's recent WhatsApp conversation
 * with the business (DishNet, 5 Dec 2026). Called server-to-server by the plugin, signed with the shared secret
 * (UcrmBridge); the secret never reaches a browser. Read-only.
 */
class UcrmBridgeController extends Controller
{
    public const MAX_PHONES = 5;

    public const MAX_MESSAGES = 40;

    public function conversation(Request $request, int $tenant): JsonResponse
    {
        $t = Tenant::query()->find($tenant);
        $secret = $t ? UcrmBridge::secret($t) : '';
        if (! $t || ! UcrmBridge::verify($secret, (string) $request->header('X-ShopBot-Timestamp', ''), (string) $request->header('X-ShopBot-Signature', ''),
            (string) $request->server('QUERY_STRING', ''), now()->getTimestamp())) {
            return response()->json(['ok' => false, 'error' => 'unauthorised'], 401);
        }
        $last9 = self::last9s((string) $request->query('phones', ''));
        if (! $last9) {
            return response()->json(['ok' => true, 'messages' => []]);
        }
        $support = array_flip(WhatsappChannel::supportInstances((int) $t->id));
        $rows = Message::withoutGlobalScopes()->where('tenant_id', $t->id)
            ->where(function ($q) use ($last9) {
                foreach ($last9 as $n) {
                    $q->orWhere('customer_phone', 'like', '%' . $n);
                }
            })
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_MESSAGES)
            ->get(['customer_phone', 'instance', 'direction', 'sender', 'body', 'created_at']);

        return response()->json(['ok' => true, 'timezone' => (string) $t->setting('timezone', 'UTC'), 'messages' => $rows->reverse()->values()->map(fn ($m) => [
            'at' => $m->created_at?->copy()->setTimezone((string) $t->setting('timezone', 'UTC'))->format('Y-m-d H:i'),
            'dir' => $m->direction === 'out' ? 'out' : 'in',
            'who' => (string) ($m->sender ?: ($m->direction === 'out' ? 'bot' : 'customer')),
            'line' => isset($support[(string) $m->instance]) ? 'support' : 'sales',
            'text' => mb_substr((string) $m->body, 0, 1000),
        ])->all()]);
    }

    /** PURE. The distinct last 9 digits of up to MAX_PHONES numbers ("+211 926 000 111, 0926000222"): split on , and ; only. */
    public static function last9s(string $phones): array
    {
        $out = [];
        foreach (preg_split('/[,;]+/', $phones) ?: [] as $p) {
            $d = preg_replace('/\D/', '', $p) ?? '';
            if (strlen($d) >= 9) {
                $out[substr($d, -9)] = true;
            }
        }

        return array_slice(array_map('strval', array_keys($out)), 0, self::MAX_PHONES);   // numeric keys come back as ints
    }
}
