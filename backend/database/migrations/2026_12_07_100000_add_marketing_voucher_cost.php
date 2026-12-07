<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-153: a marketing (admin-issued) voucher is charged to an envelope.
 *
 * - `platform_settings.marketing_voucher_envelope_id`: the envelope new charges go to (decision 4).
 * - `platform_settings.marketing_voucher_expiry_months`: the create form's default expiry (decision 3).
 * - `budget_envelope_postings.voucher_id`: the voucher a `marketing_voucher` posting charges or returns.
 * - `budget_envelope_postings.idempotency_key`: one charge, one close-out and one return per restore (decision 5).
 * - `vouchers.campaign_id`: the KOL campaign a marketing voucher was given for (decision 12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->foreignId('marketing_voucher_envelope_id')->nullable()->constrained('budget_envelopes');
            $table->unsignedTinyInteger('marketing_voucher_expiry_months')->default(3);
        });

        Schema::table('budget_envelope_postings', function (Blueprint $table) {
            $table->foreignId('voucher_id')->nullable()->index()->constrained('vouchers')->restrictOnDelete();
            $table->string('idempotency_key', 64)->nullable()->unique();
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->foreignId('campaign_id')->nullable()->index()->constrained('campaigns')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('campaign_id');
        });
        Schema::table('budget_envelope_postings', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
            $table->dropConstrainedForeignId('voucher_id');
        });
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketing_voucher_envelope_id');
            $table->dropColumn('marketing_voucher_expiry_months');
        });
    }
};
