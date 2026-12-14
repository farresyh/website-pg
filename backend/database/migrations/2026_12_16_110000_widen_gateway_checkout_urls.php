<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A gateway's checkout URL is opaque and has no length limit: Curlec hands
 * back Touch 'n Go's own cashier link, 555 characters on 2026-12-14, which
 * a 255-character column refused, so every Curlec membership checkout failed.
 * Same column type as `payment_handoffs.target`.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['membership_checkout_attempts', 'wallet_topup_attempts'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->text('checkout_url')->nullable()->change());
        }
    }

    public function down(): void
    {
        foreach (['membership_checkout_attempts', 'wallet_topup_attempts'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('checkout_url')->nullable()->change());
        }
    }
};
