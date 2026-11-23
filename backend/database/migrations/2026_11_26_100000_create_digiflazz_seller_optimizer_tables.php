<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-146 Phase 1 (Off and Dry run): the optimizer's runs, what each run
 * would change or reports, the seller snapshot (on change only, 180 days,
 * decision 16), the per-game policy (decision 2) and SKU pins (decision 15).
 * Prices are in rupiah as the panel shows them; the saving estimate is in sen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digiflazz_seller_runs', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 16);
            // schedule | admin (Run now)
            $table->string('trigger', 16)->default('schedule');
            // queued (Run now, not picked up yet) | running | completed | stopped | session_expired
            $table->string('status', 16);
            $table->text('stop_reason')->nullable();
            $table->unsignedInteger('skus_read')->default(0);
            $table->unsignedInteger('switches')->default(0);
            $table->unsignedInteger('skips')->default(0);
            $table->unsignedInteger('price_mismatches')->default(0);
            $table->bigInteger('estimated_monthly_saving_sen')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index('started_at');
        });

        Schema::create('digiflazz_seller_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('digiflazz_seller_runs')->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->nullOnDelete();
            $table->foreignId('game_id')->nullable()->constrained('games')->nullOnDelete();
            $table->string('sku', 64);
            // switch | skip | mismatch
            $table->string('action', 16);
            $table->string('reason', 32);
            $table->string('from_seller')->nullable();
            $table->unsignedInteger('from_price_idr')->nullable();
            $table->string('to_seller')->nullable();
            $table->unsignedInteger('to_price_idr')->nullable();
            // mismatch only: the price list's price for the same SKU (decision 7).
            $table->unsignedInteger('pricelist_price_idr')->nullable();
            $table->unsignedInteger('units_30d')->default(0);
            $table->bigInteger('estimated_monthly_saving_sen')->nullable();
            // dry_run in Phase 1; accepted | rejected in Phase 2.
            $table->string('outcome', 16);
            $table->index(['run_id', 'action']);
            $table->index('package_id');
            $table->index('game_id');
        });

        Schema::create('digiflazz_seller_offers', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 64);
            $table->string('seller');
            $table->unsignedInteger('price_idr');
            $table->decimal('review_avg', 3, 2);
            $table->string('rating_qty', 16);
            $table->integer('stock');
            $table->boolean('unlimited_stock');
            $table->boolean('multi');
            $table->string('start_cut_off', 8)->nullable();
            $table->string('end_cut_off', 8)->nullable();
            $table->string('sla')->nullable();
            $table->boolean('status');
            $table->smallInteger('seller_sku_status');
            $table->string('fingerprint', 191);
            $table->timestamp('seen_at');
            $table->index(['sku', 'seller']);
            $table->index('seen_at');
        });

        Schema::create('digiflazz_seller_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->unique()->constrained('games')->cascadeOnDelete();
            $table->string('policy', 16);
            $table->json('trusted_sellers')->nullable();
            $table->timestamps();
        });

        Schema::create('digiflazz_seller_pins', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('note');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digiflazz_seller_pins');
        Schema::dropIfExists('digiflazz_seller_policies');
        Schema::dropIfExists('digiflazz_seller_offers');
        Schema::dropIfExists('digiflazz_seller_decisions');
        Schema::dropIfExists('digiflazz_seller_runs');
    }
};
