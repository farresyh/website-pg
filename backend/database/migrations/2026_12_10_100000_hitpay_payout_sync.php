<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-10 addendum (PR 3b):
     * - `gateway_payouts`: what a synced gateway reports about each payout, so
     *   pending payouts, the bank-date confirmations, the month-close guard and
     *   the alerts read the last sync instead of calling the API. A payout is
     *   recorded once: `payment_settlement_id` is set in the same transaction.
     * - `payment_settlements`: the payout's currency, the amount by which its
     *   net is not its gross less its fee (`adjustment_sen`, decision 7), the
     *   gateway's estimated date and the founder's bank date (decision 3), and
     *   the founder's Accept of a variance (decision 8).
     * - `payment_gateways`: the last successful sync and the balance it read,
     *   available plus pending (the late alert's RM5 condition, 2026-12-05 review).
     */
    public function up(): void
    {
        Schema::create('gateway_payouts', function (Blueprint $table) {
            $table->id();
            $table->string('gateway');
            $table->string('external_id');
            $table->string('currency', 3);
            $table->bigInteger('amount_sen')->nullable();
            $table->string('status');
            $table->date('arrival_date')->nullable();
            $table->timestamp('gateway_created_at')->nullable();
            $table->foreignId('payment_settlement_id')->nullable()->unique()->constrained('payment_settlements');
            $table->string('unrecordable_reason')->nullable();
            $table->timestamps();
            $table->unique(['gateway', 'external_id']);
        });

        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->string('currency', 3)->default('MYR')->after('gateway');
            $table->bigInteger('adjustment_sen')->default(0)->after('file_net_sen');
            $table->date('arrival_date')->nullable()->after('date_to');
            $table->date('bank_credited_on')->nullable()->after('arrival_date');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('admin_users');
            $table->text('accept_note')->nullable();
        });
        // Every existing settlement is a CHIP file; on production all of them add up (status matched).
        DB::table('payment_settlements')->update(['adjustment_sen' => DB::raw('file_net_sen - (file_gross_sen - file_fee_sen)')]);

        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->timestamp('last_synced_at')->nullable();
            $table->bigInteger('last_sync_balance_sen')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn(['last_synced_at', 'last_sync_balance_sen']);
        });
        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('accepted_by');
            $table->dropColumn(['currency', 'adjustment_sen', 'arrival_date', 'bank_credited_on', 'accepted_at', 'accept_note']);
        });
        Schema::dropIfExists('gateway_payouts');
    }
};
