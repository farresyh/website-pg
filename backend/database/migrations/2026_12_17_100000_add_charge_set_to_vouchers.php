<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 2026-12-15 PR 5 addendum, point 2: a voucher and each use keep
 * their existing columns as the MYR book; the customer's own units sit
 * beside them, null for a MYR voucher (as on an order). No backfill: every
 * existing voucher is MYR. Neither table is read by an `llm_report_*` view.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('currency', 3)->default('MYR')->after('remaining');
            $table->unsignedBigInteger('charge_amount_minor')->nullable()->after('currency');
            $table->unsignedBigInteger('charge_remaining_minor')->nullable()->after('charge_amount_minor');
        });

        Schema::table('voucher_redemptions', function (Blueprint $table) {
            $table->unsignedBigInteger('charge_amount_minor')->nullable()->after('restored_amount');
            $table->unsignedBigInteger('charge_restored_minor')->nullable()->after('charge_amount_minor');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            $table->dropColumn(['charge_amount_minor', 'charge_restored_minor']);
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn(['currency', 'charge_amount_minor', 'charge_remaining_minor']);
        });
    }
};
