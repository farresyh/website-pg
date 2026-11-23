<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-11-23 addendum: decision 27's "no should-have-handed-over"
 * counts only drafts asked in the last N days (default 7), so a miss whose
 * cause was fixed stops blocking a category once a week of new drafts has
 * passed. The draft count and accuracy stay all-time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('live_handover_window_days')->default(7)->after('live_min_accuracy_pct');
        });
    }

    public function down(): void
    {
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->dropColumn('live_handover_window_days');
        });
    }
};
