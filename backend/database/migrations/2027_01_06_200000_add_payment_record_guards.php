<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-29 addendum, decisions 5 and 6: a form's own key, so sending
 * it twice records once (`budget_envelope_postings` already has the column),
 * and the written reason a record that looks like an earlier one was kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_transfers', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->string('duplicate_reason', 500)->nullable();
        });
        Schema::table('budget_envelope_postings', function (Blueprint $table) {
            $table->string('duplicate_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('budget_envelope_postings', fn (Blueprint $table) => $table->dropColumn('duplicate_reason'));
        Schema::table('supplier_transfers', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['idempotency_key', 'duplicate_reason']);
        });
    }
};
