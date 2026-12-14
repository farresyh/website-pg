<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-022 2026-12-14 second addendum, decisions 1 and 3: the payment
 * window is set per method and kept on the record it was set for.
 *
 * - `payment_methods.payable_minutes` (default 30, today's one value) and
 *   `qr_lifetime_seconds` (null = not shown as our own QR).
 * - `orders` and `membership_checkout_attempts` gain `payment_expires_at`,
 *   plain nullable columns (backend AGENTS.md gotcha 10: the `llm_report_*`
 *   views read `orders`). A wallet attempt already has `expires_at`.
 * - Every Pending row is backfilled to `created_at + payable_minutes`, the
 *   window the old sweep used; the sweeps also treat a null as that, so a
 *   raw insert is never stranded.
 * - PayNow 10 minutes / 480 s, QR Ph 6 minutes / 300 s (decision 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->unsignedSmallInteger('payable_minutes')->default(30);
            $table->unsignedSmallInteger('qr_lifetime_seconds')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_expires_at')->nullable();
            $table->index(['payment_status', 'payment_expires_at']);
        });

        Schema::table('membership_checkout_attempts', function (Blueprint $table) {
            $table->timestamp('payment_expires_at')->nullable();
            $table->index(['status', 'payment_expires_at']);
        });

        DB::table('payment_methods')->where('channel_code', 'paynow_a')->update(['payable_minutes' => 10, 'qr_lifetime_seconds' => 480]);
        DB::table('payment_methods')->where('channel_code', 'qrph_a')->update(['payable_minutes' => 6, 'qr_lifetime_seconds' => 300]);

        $minutes = (int) config('services.payment.payable_minutes');
        foreach (['orders' => 'payment_status', 'membership_checkout_attempts' => 'status'] as $table => $status) {
            DB::table($table)->where($status, 'pending')->whereNull('payment_expires_at')->orderBy('id')
                ->each(fn (object $row) => DB::table($table)->where('id', $row->id)
                    ->update(['payment_expires_at' => Carbon::parse($row->created_at)->addMinutes($minutes)]));
        }
    }

    public function down(): void
    {
        Schema::table('membership_checkout_attempts', function (Blueprint $table) {
            $table->dropIndex(['status', 'payment_expires_at']);
            $table->dropColumn('payment_expires_at');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_status', 'payment_expires_at']);
            $table->dropColumn('payment_expires_at');
        });
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn(['payable_minutes', 'qr_lifetime_seconds']);
        });
    }
};
