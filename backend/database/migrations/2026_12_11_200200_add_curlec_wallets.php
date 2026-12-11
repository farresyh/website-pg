<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-11 Curlec addendum, decisions 1–2 and 16: Touch 'n Go,
     * GrabPay and Boost through Curlec. All ship off; the same `method_key` as
     * the HitPay rows, so switching one on turns HitPay's off (decision 3);
     * storefront and Membership only; 1.62% (1.5% plus an assumed 8% SST,
     * set again in the panel once the first payment's `fee` is read).
     */
    private const ROWS = [
        ['channel_code' => 'tng_b', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet"],
        ['channel_code' => 'grab_b', 'method_key' => 'grabpay', 'label' => 'GrabPay'],
        ['channel_code' => 'boost_b', 'method_key' => 'boost', 'label' => 'Boost'],
    ];

    public function up(): void
    {
        // Only on an installation that already has its methods (production): a
        // fresh database (tests, e2e) is seeded later and has no use for an off row.
        if (! DB::table('payment_methods')->exists()) {
            return;
        }
        foreach (self::ROWS as $row) {
            if (DB::table('payment_methods')->where('channel_code', $row['channel_code'])->exists()) {
                continue;
            }
            DB::table('payment_methods')->insert($row + [
                'category' => 'ewallet',
                'gateway' => 'curlec',
                'is_active' => false,
                'percentage_rate' => 1.62,
                'flat_fee_sen' => 0,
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
    }
};
