<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 decision 2 (2026-12-16 PR 7 addendum, point 2): the foreign regions an
 * admin has switched on for an owned brand, as `Region` codes. Malaysia is never
 * listed: every brand sells there. Read only through `Affiliate::sellsIn()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliates', function (Blueprint $table) {
            $table->json('regions')->nullable()->after('night_market_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('affiliates', function (Blueprint $table) {
            $table->dropColumn('regions');
        });
    }
};
