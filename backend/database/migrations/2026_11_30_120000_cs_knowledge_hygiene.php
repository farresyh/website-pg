<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-11-30 addendum: decision 11's staff takeover period becomes a
 * setting now that Shadow reads it (4), and `use_count`, never written, goes (9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('takeover_hours')->default(12)->after('burst_wait_seconds');
        });
        Schema::table('cs_knowledge_entries', function (Blueprint $table) {
            $table->dropColumn('use_count');
        });
    }

    public function down(): void
    {
        Schema::table('cs_knowledge_entries', function (Blueprint $table) {
            $table->unsignedInteger('use_count')->default(0);
        });
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->dropColumn('takeover_hours');
        });
    }
};
