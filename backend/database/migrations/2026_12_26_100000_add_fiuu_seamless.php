<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-19 Fiuu addendum.
     *
     * - `payment_handoffs.expires_at` (decision 5): a hand-off refuses once
     *   its payment's window has passed, for every kind.
     * - `payment_transaction_id` on orders and membership attempts (decision
     *   10): the gateway's id for the payment that paid it, so a second paid
     *   payment for the same record raises an alert. Plain nullable columns
     *   (backend AGENTS.md gotcha 10: the `llm_report_*` views read `orders`).
     * - Fiuu's Touch 'n Go and GrabPay rows (decisions 1–3, 16): off, the
     *   same `method_key` as Curlec's so the one-action switch moves them;
     *   storefront and Membership only; RM2,000 at most; Fiuu's fees carry no SST.
     */
    private const ROWS = [
        ['channel_code' => 'tng_f', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'percentage_rate' => 1.50],
        ['channel_code' => 'grab_f', 'method_key' => 'grabpay', 'label' => 'GrabPay', 'percentage_rate' => 1.40],
    ];

    public function up(): void
    {
        // Each column is skipped when present, so a run stopped part-way can run again.
        foreach (['payment_handoffs' => 'expires_at', 'orders' => 'payment_transaction_id', 'membership_checkout_attempts' => 'payment_transaction_id'] as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                continue;
            }
            Schema::table($table, fn (Blueprint $t) => $column === 'expires_at' ? $t->timestamp($column)->nullable() : $t->string($column, 64)->nullable());
        }

        // Only on an installation that already has its methods (production), as Curlec's rows.
        if (! DB::table('payment_methods')->exists()) {
            return;
        }
        foreach (self::ROWS as $row) {
            if (DB::table('payment_methods')->where('channel_code', $row['channel_code'])->exists()) {
                continue;
            }
            DB::table('payment_methods')->insert($row + [
                'category' => 'ewallet',
                'gateway' => 'fiuu',
                'is_active' => false,
                'flat_fee_minor' => 0,
                'max_order_minor' => 200000,
                'offered_storefront' => true,
                'offered_membership' => true,
                'offered_reseller_topup' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('payment_methods')->whereIn('channel_code', array_column(self::ROWS, 'channel_code'))->delete();
        Schema::table('membership_checkout_attempts', fn (Blueprint $table) => $table->dropColumn('payment_transaction_id'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('payment_transaction_id'));
        Schema::table('payment_handoffs', fn (Blueprint $table) => $table->dropColumn('expires_at'));
    }
};
