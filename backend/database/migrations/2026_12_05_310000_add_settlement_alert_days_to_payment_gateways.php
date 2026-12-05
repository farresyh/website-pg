<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** ADR-022 2026-12-04 addendum, decision 25: "alert if not settled after N days", per gateway; null reads as the default. */
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->unsignedSmallInteger('settlement_alert_days')->nullable()->after('api_config');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn('settlement_alert_days');
        });
    }
};
