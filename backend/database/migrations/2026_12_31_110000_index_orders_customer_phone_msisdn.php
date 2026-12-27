<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-12-27 third addendum: every support question without an order
 * number looks its sender's orders up by phone. The admin order search reads
 * the same column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->index('customer_phone_msisdn'));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(['customer_phone_msisdn']));
    }
};
