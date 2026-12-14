<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 decision 12 and the 2026-12-14 addendum, decision 2 (PR 4b): the
 * customer's own money on a foreign order. A Malaysian order keeps every
 * charge column null; its charge is its MYR book (`Order::expectedCharge()`).
 * Plain nullable columns, no foreign key: the `llm_report_*` views read
 * `orders`, and sqlite would rebuild the table for a constraint
 * (backend/AGENTS.md, gotcha 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('region', 2)->default('MY');
            $table->string('currency', 3)->default('MYR');
            $table->unsignedBigInteger('fx_quote_id')->nullable();
            // The quote's mid, 1 MYR = X local: what the MYR book was taken at.
            $table->decimal('fx_rate', 20, 10)->nullable();
            $table->unsignedBigInteger('charge_selling_minor')->nullable();
            $table->unsignedBigInteger('charge_promo_minor')->nullable();
            $table->unsignedBigInteger('charge_voucher_minor')->nullable();
            $table->unsignedBigInteger('charge_fee_minor')->nullable();
            $table->unsignedBigInteger('charge_amount_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'region', 'currency', 'fx_quote_id', 'fx_rate',
                'charge_selling_minor', 'charge_promo_minor', 'charge_voucher_minor', 'charge_fee_minor', 'charge_amount_minor',
            ]);
        });
    }
};
