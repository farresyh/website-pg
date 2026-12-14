<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 decisions 6–7 and the 2026-12-13 quote addendum: what the founder
 * tunes per foreign region, and the published daily selling quote.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('region_settings', function (Blueprint $table) {
            $table->string('region', 2)->primary();
            // off | hitpay_probe | open_er_api. Off until HitPay confirms the daily probe (decision 2).
            $table->string('quote_source', 20)->default('off');
            $table->unsignedSmallInteger('buffer_bps')->default(50);
            $table->timestamps();
        });

        DB::table('region_settings')->insert([
            ['region' => 'SG', 'created_at' => now(), 'updated_at' => now()],
            ['region' => 'PH', 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::create('fx_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('currency', 3);
            // 1 MYR = X local, at mid, as the source returns it (decision 3).
            $table->decimal('local_per_myr', 20, 10);
            $table->string('source', 20);
            // open.er-api's rate at publish; null = skipped (decision 6).
            $table->decimal('cross_check_rate', 20, 10)->nullable();
            // The buffer the price is computed with, so an order's price can be reproduced.
            $table->unsignedSmallInteger('buffer_bps');
            $table->timestamp('valid_from');
            $table->timestamp('valid_until');
            $table->timestamps();
            $table->unique(['currency', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_quotes');
        Schema::dropIfExists('region_settings');
    }
};
