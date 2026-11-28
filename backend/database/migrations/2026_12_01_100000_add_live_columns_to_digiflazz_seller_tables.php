<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-146 2026-11-29 addendum (Phase 2, Live): a switch records the seller
 * SKU it saves, and a run what its accepted saves are worth a month beside
 * what all its suggestions would be (S7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digiflazz_seller_decisions', function (Blueprint $table) {
            $table->string('to_seller_sku_id', 64)->nullable()->after('to_price_idr');
        });

        Schema::table('digiflazz_seller_runs', function (Blueprint $table) {
            $table->bigInteger('saved_monthly_saving_sen')->nullable()->after('estimated_monthly_saving_sen');
        });
    }

    public function down(): void
    {
        Schema::table('digiflazz_seller_decisions', function (Blueprint $table) {
            $table->dropColumn('to_seller_sku_id');
        });

        Schema::table('digiflazz_seller_runs', function (Blueprint $table) {
            $table->dropColumn('saved_monthly_saving_sen');
        });
    }
};
