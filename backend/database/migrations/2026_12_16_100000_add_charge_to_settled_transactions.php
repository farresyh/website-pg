<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 decision 15 (2026-12-14 settlement addendum): a settled row keeps
 * what the payer was charged beside the MYR the gateway paid (`amount_sen`),
 * and the matched record's expected charge as it stood when the row was
 * written, so every amount check compares charge with charge in one place
 * (`SettledTransaction::hasGrossMismatch()`).
 *
 * Every existing row is MYR: charged = its gross, expected = its local gross.
 * No `llm_report_*` view reads this table, so plain columns are safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->string('charge_currency', 3)->default('MYR');
            $table->unsignedBigInteger('charge_amount_minor')->nullable();
            $table->string('local_charge_currency', 3)->nullable();
            $table->unsignedBigInteger('local_charge_minor')->nullable();
        });

        DB::table('chip_settled_transactions')->update(['charge_amount_minor' => DB::raw('amount_sen')]);
        DB::table('chip_settled_transactions')->whereNotNull('local_gross_sen')
            ->update(['local_charge_currency' => 'MYR', 'local_charge_minor' => DB::raw('local_gross_sen')]);
    }

    public function down(): void
    {
        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->dropColumn(['charge_currency', 'charge_amount_minor', 'local_charge_currency', 'local_charge_minor']);
        });
    }
};
