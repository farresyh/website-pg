<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-135 2026-11-26 addendum: why a top-up ended unpaid
 * (`WalletTopupEndCause`), written with the move out of `pending`; shown on
 * the portal's Billing tab (ADR-131 2026-11-26 addendum). Null for paid,
 * pending, and attempts that ended before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_topup_attempts', function (Blueprint $table) {
            $table->string('end_cause', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_topup_attempts', function (Blueprint $table) {
            $table->dropColumn('end_cause');
        });
    }
};
