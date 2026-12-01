<?php

namespace App\Services\Crm;

use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappChannel;
use Illuminate\Support\Facades\Cache;

/**
 * The business's own WhatsApp numbers and its people's phones — never a customer (DishNet, 1 Dec 2026: the main
 * line, Mecklyne's line and Justus's phone were all in the customer list, with names), and the names of its people.
 */
class OwnNumbers
{
    /** @return list<string> digits */
    public static function for(Tenant $t): array
    {
        return Cache::remember("own_numbers:{$t->id}", 300, function () use ($t) {
            $d = fn ($p) => preg_replace('/\D/', '', (string) $p) ?? '';
            $all = array_merge(
                [(string) $t->whatsapp_number],
                WhatsappChannel::where('tenant_id', $t->id)->pluck('number')->all(),
                User::where('tenant_id', $t->id)->pluck('phone')->all(),
                $t->ownerAlertNumbers(),
            );

            return array_values(array_unique(array_filter(array_map($d, $all), fn ($p) => strlen($p) >= 8)));
        });
    }

    /** @return list<string> */
    public static function staffNames(Tenant $t): array
    {
        return Cache::remember("staff_names:{$t->id}", 300, fn () => array_values(array_filter(
            User::where('tenant_id', $t->id)->pluck('name')->map(fn ($n) => trim((string) $n))->all()
        )));
    }
}
