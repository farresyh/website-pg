<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-04 addendum, decisions 17 and 20. HitPay's GET has no
     * direct link, so the adapter keeps the one from the create. The Touch
     * 'n Go row ships off (decision 7) with a neutral channel code, on the
     * storefront and Membership only (decision 2), at 1.9% (decision 4).
     */
    public function up(): void
    {
        Schema::create('hitpay_direct_links', function (Blueprint $table) {
            $table->string('payment_request_id')->primary();
            $table->text('direct_link_url');
            $table->timestamp('created_at')->nullable();
        });

        // Only on an installation that already has its methods (production): a
        // fresh database (tests, e2e) is seeded later and has no use for an off row.
        if (DB::table('payment_methods')->exists() && ! DB::table('payment_methods')->where('channel_code', 'tng_a')->exists()) {
            DB::table('payment_methods')->insert([
                'channel_code' => 'tng_a',
                'method_key' => 'tng',
                'label' => "Touch 'n Go eWallet",
                'category' => 'ewallet',
                'gateway' => 'hitpay',
                'is_active' => false,
                'percentage_rate' => 1.90,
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
        DB::table('payment_methods')->where('channel_code', 'tng_a')->delete();
        Schema::dropIfExists('hitpay_direct_links');
    }
};
