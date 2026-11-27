<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-141 decision 34 (2026-11-27 addendum): the switch for the storefront's
 * recent-purchases ticker, in Settings → Platform. On by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('recent_purchases_ticker_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('recent_purchases_ticker_enabled');
        });
    }
};
