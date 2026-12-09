<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-09 addendum, decision 25: the first financial period may
 * run up to 18 months from incorporation (23 September 2026), so a month
 * alone can't say when it ends. Stores the first year end's date; each later
 * year ends 12 months after the one before. Replaces
 * `financial_year_end_month` (2026_12_09_140000, never released).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->date('first_financial_year_end')->default('2026-12-31');
        });
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('financial_year_end_month');
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('financial_year_end_month')->default(12);
        });
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('first_financial_year_end');
        });
    }
};
