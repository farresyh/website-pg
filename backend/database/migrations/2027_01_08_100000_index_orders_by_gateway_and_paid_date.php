<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-29 addendum, decision 14: "paid on this gateway and not
 * settled" is asked per gateway by the month close, its preview, the
 * Dashboard and the daily alert. Without it each one reads every paid order,
 * even for a gateway nobody has paid with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->index(['payment_gateway', 'payment_status', 'paid_at'], 'orders_gateway_status_paid_index'));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex('orders_gateway_status_paid_index'));
    }
};
