<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** ADR-022 2026-12-11 Curlec addendum, decision 15: when each gateway's webhook last delivered a paid event we acted on. */
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->timestamp('last_paid_webhook_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn('last_paid_webhook_at');
        });
    }
};
