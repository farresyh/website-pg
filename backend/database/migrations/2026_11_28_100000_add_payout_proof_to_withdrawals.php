<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-11-25 addendum, decision 7: a completed payout records the
 * bank transfer it stands for. No backfill: no withdrawal has been paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->date('transferred_on')->nullable()->after('processed_at');
            $table->string('bank_reference', 100)->nullable()->after('transferred_on');
            $table->string('proof_path')->nullable()->after('bank_reference');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->dropColumn(['transferred_on', 'bank_reference', 'proof_path']);
        });
    }
};
