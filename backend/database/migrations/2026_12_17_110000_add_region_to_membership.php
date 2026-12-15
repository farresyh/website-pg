<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 2026-12-15 PR 5 addendum, points 7–11 (PR 5b): a plan's price per
 * currency, a membership's region, a membership checkout attempt's charge set
 * beside its MYR book, and an order's quota debit in the membership's units.
 *
 * `memberships` and `orders` are read by `llm_report_*` views, so only plain
 * nullable or defaulted columns are added there (backend/AGENTS.md gotcha 10).
 * Every existing row is Malaysian: the defaults are its truth, no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_plan_id')->constrained('membership_plans')->cascadeOnDelete();
            $table->string('currency', 3);
            $table->unsignedInteger('fee_minor');
            $table->unsignedInteger('quota_minor');
            $table->timestamps();
            $table->unique(['membership_plan_id', 'currency']);
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->string('region', 2)->default('MY')->after('membership_plan_id');
        });

        Schema::table('membership_checkout_attempts', function (Blueprint $table) {
            $table->string('region', 2)->default('MY')->after('membership_plan_id');
            $table->string('currency', 3)->default('MYR')->after('region');
            $table->unsignedBigInteger('fx_quote_id')->nullable()->after('currency');
            $table->decimal('fx_rate', 20, 10)->nullable()->after('fx_quote_id');
            $table->unsignedInteger('charge_fee_minor')->nullable()->after('total_charged_sen');
            $table->unsignedInteger('charge_amount_minor')->nullable()->after('charge_fee_minor');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('member_quota_minor')->nullable()->after('member_quota_sen');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('member_quota_minor'));
        Schema::table('membership_checkout_attempts', fn (Blueprint $table) => $table->dropColumn(['region', 'currency', 'fx_quote_id', 'fx_rate', 'charge_fee_minor', 'charge_amount_minor']));
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn('region'));
        Schema::dropIfExists('membership_plan_prices');
    }
};
