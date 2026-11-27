<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-141 decision 22 (item 187 PR 4a): why a card was dealt, so the page
 * can say it ("Because you often top up MLBB", "Try this", "Bigger pack").
 * upsize | try | usual | popular. Nullable: cards dealt before this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('night_market_cards', function (Blueprint $table) {
            $table->string('kind', 10)->nullable()->after('is_upsize');
        });
    }

    public function down(): void
    {
        Schema::table('night_market_cards', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
