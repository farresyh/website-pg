<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 PR 6 (payout and accounting; 2026-12-03 addendum W1–W12).
 *
 * - Clipper bank details (W3, W4): encrypted on the model (T10), so `text` columns; written only
 *   by ClipperBankDetailsService, each change kept in `clipper_bank_changes`.
 * - The withdrawal snapshots the payee's legal name, SWIFT and bank country, and the TT fee the
 *   clipper bears (decision 39, S16). `amount` stays the gross that approve debits.
 * - `withdrawal_changes` audits an amount shrunk at approve (S14, W7) and the TT fee edited.
 * - `budget_envelope_postings.withdrawal_id` links a clipper payout's expense to its ticket
 *   (decision 41, S15); unique, one posting per payout (W9).
 * - The payout settings (W2, W6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clippers', function (Blueprint $table) {
            $table->text('legal_name')->nullable()->after('display_name');
            $table->text('bank_name')->nullable();
            $table->text('bank_account_no')->nullable();
            $table->text('bank_account_holder')->nullable();
            // Plain: the payout plan picks the minimum and the TT fee from it (W2).
            $table->char('bank_country', 2)->nullable();
            $table->text('swift_bic')->nullable();
        });

        Schema::create('clipper_bank_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clipper_id')->index()->constrained('clippers');
            $table->foreignId('affiliate_user_id')->nullable()->constrained('affiliate_users');
            // Encrypted JSON of legal name + the five bank fields, before and after.
            $table->text('old_details')->nullable();
            $table->text('new_details');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('withdrawals', function (Blueprint $table) {
            $table->string('payee_legal_name')->nullable()->after('bank_account_holder');
            $table->char('bank_country', 2)->nullable()->after('payee_legal_name');
            $table->string('swift_bic', 11)->nullable()->after('bank_country');
            $table->unsignedInteger('transfer_fee_sen')->default(0)->after('amount');
        });

        Schema::create('withdrawal_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('withdrawal_id')->index()->constrained('withdrawals');
            $table->string('field', 32);
            $table->bigInteger('old_value');
            $table->bigInteger('new_value');
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users');
            $table->string('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('budget_envelope_postings', function (Blueprint $table) {
            $table->foreignId('withdrawal_id')->nullable()->unique()->constrained('withdrawals')->restrictOnDelete();
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedInteger('clip_payout_min_my_sen')->default(5000);
            $table->unsignedInteger('clip_payout_min_foreign_sen')->default(10000);
            $table->unsignedInteger('clip_tt_fee_sen')->default(1468);
            $table->foreignId('clip_payout_envelope_id')->nullable()->constrained('budget_envelopes');
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('clip_payout_envelope_id');
            $table->dropColumn(['clip_payout_min_my_sen', 'clip_payout_min_foreign_sen', 'clip_tt_fee_sen']);
        });
        Schema::table('budget_envelope_postings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('withdrawal_id');
        });
        Schema::dropIfExists('withdrawal_changes');
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->dropColumn(['payee_legal_name', 'bank_country', 'swift_bic', 'transfer_fee_sen']);
        });
        Schema::dropIfExists('clipper_bank_changes');
        Schema::table('clippers', function (Blueprint $table) {
            $table->dropColumn(['legal_name', 'bank_name', 'bank_account_no', 'bank_account_holder', 'bank_country', 'swift_bic']);
        });
    }
};
