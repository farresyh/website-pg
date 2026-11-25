<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-11-25 addendum, decision 3: the rows behind every figure of
 * the close's cash equation, frozen with it. Null on a close taken before
 * this column existed (September and October 2026); the month-end pack
 * rebuilds those and shows any difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->json('position_lines')->nullable()->after('equation');
        });
    }

    public function down(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->dropColumn('position_lines');
        });
    }
};
