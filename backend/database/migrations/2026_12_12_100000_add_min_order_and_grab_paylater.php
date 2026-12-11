<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-11 PayLater addendum:
     * - decision 6: a per-method minimum order (fee base, sen; 0 = none), per row like the fee;
     * - decisions 1–4: Grab PayLater on HitPay, off, storefront only, 6.5%, RM20 minimum,
     *   its own `paylater` category and a channel code that is not GrabPay's.
     */
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->unsignedInteger('min_order_sen')->default(0)->after('flat_fee_sen');
        });

        // Only on an installation that already has its methods (production), as the GrabPay row did.
        if (DB::table('payment_methods')->exists() && ! DB::table('payment_methods')->where('channel_code', 'paylater_grab_a')->exists()) {
            DB::table('payment_methods')->insert([
                'channel_code' => 'paylater_grab_a',
                'method_key' => 'grab_paylater',
                'label' => 'PayLater by Grab',
                'category' => 'paylater',
                'gateway' => 'hitpay',
                'is_active' => false,
                'percentage_rate' => 6.50,
                'flat_fee_sen' => 0,
                'min_order_sen' => 2000,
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
        DB::table('payment_methods')->where('channel_code', 'paylater_grab_a')->delete();
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn('min_order_sen');
        });
    }
};
