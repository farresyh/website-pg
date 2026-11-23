<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-146 2026-11-23 addendum item 13: a seller can list several seller SKUs
 * for one product at different prices, so a snapshot row is keyed by the
 * seller SKU, not the seller name. Rows written before this have none and
 * are history only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digiflazz_seller_offers', function (Blueprint $table) {
            $table->string('seller_sku_id', 64)->nullable()->after('seller');
            $table->index(['sku', 'seller_sku_id']);
        });
    }

    public function down(): void
    {
        Schema::table('digiflazz_seller_offers', function (Blueprint $table) {
            $table->dropIndex(['sku', 'seller_sku_id']);
            $table->dropColumn('seller_sku_id');
        });
    }
};
