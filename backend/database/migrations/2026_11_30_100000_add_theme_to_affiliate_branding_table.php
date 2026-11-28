<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-150 decisions 9–10: one `theme` column in place of `theme_preset` +
 * `theme_mode`. Expand step: added and backfilled here; the old columns stay,
 * kept in step by the writers, until the contract release drops them.
 * Cyber Bumblebee dark becomes `bumblebee-dark`; any other preset in dark
 * (none on production, 2026-11-28) becomes its light theme.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_branding', function (Blueprint $table) {
            $table->string('theme')->default('default')->after('store_name');
        });

        DB::table('affiliate_branding')->update(['theme' => DB::raw(
            "CASE WHEN theme_preset = 'bumblebee' AND theme_mode = 'dark' THEN 'bumblebee-dark' "
            ."WHEN theme_preset IN ('bumblebee', 'redgiants', 'emerald', 'cobalt') THEN theme_preset "
            ."ELSE 'default' END",
        )]);
    }

    public function down(): void
    {
        Schema::table('affiliate_branding', function (Blueprint $table) {
            $table->dropColumn('theme');
        });
    }
};
