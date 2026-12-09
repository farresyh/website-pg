<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-055 2026-12-08 addendum (item 150): the buyer promo's switches and saving threshold. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('buyer_promo_enabled')->default(true);
            $table->boolean('buyer_promo_whatsapp_enabled')->default(true);
            $table->unsignedInteger('buyer_promo_min_saving_sen')->default(200);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['buyer_promo_enabled', 'buyer_promo_whatsapp_enabled', 'buyer_promo_min_saving_sen']);
        });
    }
};
