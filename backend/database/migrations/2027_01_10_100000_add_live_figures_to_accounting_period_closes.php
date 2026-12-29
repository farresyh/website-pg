<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-29 second addendum, decision 4: the net profit, and for the
 * latest close its position, as the nightly check last saw them. Null until
 * the first check, which compares with the close itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->json('live_figures')->nullable()->after('live_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->dropColumn('live_figures');
        });
    }
};
