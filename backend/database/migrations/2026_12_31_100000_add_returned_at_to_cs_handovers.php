<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-136 2026-12-27 addendum: when staff gave the chat back to the assistant. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cs_handovers', function (Blueprint $table) {
            $table->timestamp('returned_at')->nullable()->after('closed_by');
        });
    }

    public function down(): void
    {
        Schema::table('cs_handovers', function (Blueprint $table) {
            $table->dropColumn('returned_at');
        });
    }
};
