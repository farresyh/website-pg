<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-29 addendum, decision 12: the accounting pages ask for one
 * type's rows in a range of dates. Without this they read every row of the
 * type since the first day, more each month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_entries', fn (Blueprint $table) => $table->index(['type', 'created_at'], 'ledger_entries_type_created_at_index'));
    }

    public function down(): void
    {
        Schema::table('ledger_entries', fn (Blueprint $table) => $table->dropIndex('ledger_entries_type_created_at_index'));
    }
};
