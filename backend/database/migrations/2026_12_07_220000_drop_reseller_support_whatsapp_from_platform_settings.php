<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reactivation number is the primary brand's support WhatsApp number
 * (Admin → Settings → Store), not a second copy; both held +601143013150
 * on production on 2026-12-07.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('reseller_support_whatsapp');
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->string('reseller_support_whatsapp', 32)->nullable();
        });
    }
};
