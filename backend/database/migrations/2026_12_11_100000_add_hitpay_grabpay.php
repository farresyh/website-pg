<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-04 addendum, decision 1 ("GrabPay can be added later as
     * one more method row"), as Touch 'n Go was: ships off (decision 7), a
     * neutral channel code (decision 20), storefront and Membership only
     * (decision 2), 2% (hitpayapp.com/my/pricing, read 2026-12-11).
     */
    public function up(): void
    {
        // Only on an installation that already has its methods (production): a
        // fresh database (tests, e2e) is seeded later and has no use for an off row.
        if (DB::table('payment_methods')->exists() && ! DB::table('payment_methods')->where('channel_code', 'grab_a')->exists()) {
            DB::table('payment_methods')->insert([
                'channel_code' => 'grab_a',
                'method_key' => 'grabpay',
                'label' => 'GrabPay',
                'category' => 'ewallet',
                'gateway' => 'hitpay',
                'is_active' => false,
                'percentage_rate' => 2.00,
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
        DB::table('payment_methods')->where('channel_code', 'grab_a')->delete();
    }
};
