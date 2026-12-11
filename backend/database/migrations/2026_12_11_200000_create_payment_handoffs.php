<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-11 Curlec addendum, decision 8: one gateway-neutral
     * store of where a customer is sent to pay, because a gateway's GET does
     * not return it (HitPay's direct link, Curlec's parsed redirect or form).
     *
     * Expand step: HitPay's existing links are copied in, and
     * `hitpay_direct_links` stays (HitPay still reads it as a fallback for a
     * link the release before this one wrote during the deploy). A later PR
     * drops it.
     */
    public function up(): void
    {
        Schema::create('payment_handoffs', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('gateway', 32);
            $table->string('payment_ref');
            // `url`: send the customer to `target`. `form`: our own page posts `fields` to `target`.
            $table->string('kind', 8);
            $table->text('target');
            // Encrypted by the model: a form can carry the customer's contact and the gateway's hash.
            $table->text('fields')->nullable();
            // Where the gateway's return lands the customer (decision 9).
            $table->text('return_url')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['gateway', 'payment_ref']);
        });

        DB::table('hitpay_direct_links')->orderBy('payment_request_id')->each(function (object $link) {
            DB::table('payment_handoffs')->insertOrIgnore([
                'token' => Str::random(43),
                'gateway' => 'hitpay',
                'payment_ref' => $link->payment_request_id,
                'kind' => 'url',
                'target' => $link->direct_link_url,
                'created_at' => $link->created_at,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_handoffs');
    }
};
