<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a WhatsApp number is for (DishNet, 5 Dec 2026: the Technical Support number +211 921 443 002 is answered
 * by ShopBot as a support engineer, not a salesperson). 'support' = the support line (IspSupportTurn); null =
 * as before (sales / the business). Nullable: every existing number and every other business is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $t) {
            if (! Schema::hasColumn('whatsapp_channels', 'purpose')) {
                $t->string('purpose', 16)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $t) {
            if (Schema::hasColumn('whatsapp_channels', 'purpose')) {
                $t->dropColumn('purpose');
            }
        });
    }
};
