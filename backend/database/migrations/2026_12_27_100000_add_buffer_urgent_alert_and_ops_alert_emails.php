<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-115 2026-12-20 addendum: the urgent low-balance email's claim, beside
 * `low_balance_alerted_at` (now one claim per shortage, not per day).
 * ADR-039 2026-12-20 addendum: Settings → Platform "Alert emails", where every
 * ops alert goes; empty means every active admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->timestamp('low_balance_urgent_alerted_at')->nullable()->after('low_balance_alerted_at');
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->json('ops_alert_emails')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('ops_alert_emails');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('low_balance_urgent_alerted_at');
        });
    }
};
