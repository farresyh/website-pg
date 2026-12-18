<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `llm_report_orders` sums settled rows per order twice (settled_sen,
 * fx_difference_sen) and `SettledTransaction` looks them up by match. Without
 * this index each order scanned the whole table: a view-wide COUNT(*) took
 * over 10 s on prod (2026-12-18, MCP query-reports).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->index(['matched_type', 'matched_id']);
        });
    }

    public function down(): void
    {
        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->dropIndex(['matched_type', 'matched_id']);
        });
    }
};
