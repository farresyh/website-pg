<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-11-25 (Monthly Summary speed) addendum, decision 3: the
 * closed month's operating profit as last recomputed by the nightly check,
 * so the preview needn't recompute every earlier month. Null until the
 * first check; a reader then computes it live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->bigInteger('live_operating_profit_sen')->nullable()->after('operating_profit_sen');
            $table->timestamp('live_checked_at')->nullable()->after('live_operating_profit_sen');
        });
    }

    public function down(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->dropColumn(['live_operating_profit_sen', 'live_checked_at']);
        });
    }
};
