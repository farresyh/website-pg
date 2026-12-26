<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-12-26 addendum, PR 3: since when the assistant cannot answer,
 * and the founder's "wrong answer" mark. The columns of the paid judge and
 * writer are no longer read or written; they are dropped once their rows have
 * aged out (PRD §16 item 158).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->timestamp('failing_since')->nullable()->after('cost_cap_tripped_at');
        });
        Schema::table('cs_bot_drafts', function (Blueprint $table) {
            $table->timestamp('marked_wrong_at')->nullable()->after('cs_handover_id');
            $table->foreignId('marked_wrong_by')->nullable()->after('marked_wrong_at')->constrained('admin_users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cs_bot_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marked_wrong_by');
            $table->dropColumn('marked_wrong_at');
        });
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->dropColumn('failing_since');
        });
    }
};
