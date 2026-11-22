<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-147 decision 14: a paid order held through a supplier's scheduled
 * cutoff is not sent before this instant. Set once (an order is held at
 * most once) and kept after the release as the record of the hold. A plain
 * nullable column: `orders` is read by the llm_report_* views (backend
 * AGENTS.md gotcha 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('fulfil_not_before')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('fulfil_not_before');
        });
    }
};
