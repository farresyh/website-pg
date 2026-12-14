<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-154 2026-12-14 addendum, decision 4 (4a): a payment method row is
     * per method and currency.
     * - `currency` (MYR for every existing row);
     * - `flat_fee_sen` and `min_order_sen` become `*_minor` (decision 16);
     * - `min_fee_minor`, `max_order_minor` and optional `fee_bands`
     *   (`[{from_minor, percentage_rate, flat_fee_minor}]`, on the charged total);
     * - PayNow (SGD), QR Ph and GCash (PHP) on HitPay, off, storefront only,
     *   at HitPay's emailed rates and limits (ADR-154 2026-12-13 addendum).
     */
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->renameColumn('flat_fee_sen', 'flat_fee_minor');
            $table->renameColumn('min_order_sen', 'min_order_minor');
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->string('currency', 3)->default('MYR')->after('gateway');
            $table->unsignedInteger('min_fee_minor')->default(0)->after('min_order_minor');
            $table->unsignedInteger('max_order_minor')->nullable()->after('min_fee_minor');
            $table->json('fee_bands')->nullable()->after('max_order_minor');
        });

        // Only on an installation that already has its methods (production), as the HitPay rows did.
        if (! DB::table('payment_methods')->exists()) {
            return;
        }

        $rows = [
            // 0.9% (min S$0.20) below S$100, 0.65% + S$0.30 from S$100; S$0.50–S$5,000.
            ['paynow_a', 'paynow', 'PayNow', 'SGD', 0.90, 0, 20, 50, 500000, [['from_minor' => 10000, 'percentage_rate' => 0.65, 'flat_fee_minor' => 30]]],
            // 1% or ₱20, whichever is higher; ₱20–₱65,000.
            ['qrph_a', 'qrph', 'QR Ph', 'PHP', 1.00, 0, 2000, 2000, 6500000, null],
            ['gcash_a', 'gcash', 'GCash', 'PHP', 2.30, 0, 0, 0, null, null],
        ];

        foreach ($rows as [$channel, $key, $label, $currency, $rate, $flat, $minFee, $minOrder, $maxOrder, $bands]) {
            DB::table('payment_methods')->insertOrIgnore([
                'channel_code' => $channel,
                'method_key' => $key,
                'label' => $label,
                'category' => $key === 'gcash' ? 'ewallet' : 'qr',
                'gateway' => 'hitpay',
                'currency' => $currency,
                'is_active' => false,
                'percentage_rate' => $rate,
                'flat_fee_minor' => $flat,
                'min_order_minor' => $minOrder,
                'min_fee_minor' => $minFee,
                'max_order_minor' => $maxOrder,
                'fee_bands' => $bands === null ? null : json_encode($bands),
                'offered_storefront' => true,
                'offered_membership' => false,
                'offered_reseller_topup' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('payment_methods')->whereIn('channel_code', ['paynow_a', 'qrph_a', 'gcash_a'])->delete();

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn(['currency', 'min_fee_minor', 'max_order_minor', 'fee_bands']);
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->renameColumn('flat_fee_minor', 'flat_fee_sen');
            $table->renameColumn('min_order_minor', 'min_order_sen');
        });
    }
};
