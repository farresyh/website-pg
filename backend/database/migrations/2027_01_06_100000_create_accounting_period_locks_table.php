<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-29 addendum, decision 3: one row, only ever locked. A write
 * dated in an accounting month holds it shared; the month close holds it alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_period_locks', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('accounting_period_locks')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_period_locks');
    }
};
