<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-09 addendum, decision 5: the accountant's summary journal,
 * frozen with the close. Null on a close taken before this column existed
 * (September to November 2026); `CloseJournal` builds those on read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->json('journal')->nullable()->after('position_lines');
        });
    }

    public function down(): void
    {
        Schema::table('accounting_period_closes', function (Blueprint $table) {
            $table->dropColumn('journal');
        });
    }
};
