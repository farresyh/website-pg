<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-150 PR 2 (founder, 2026-11-28): Cyber Bumblebee dark is replaced by
 * Black Gold, built from PajoStore's logo. The old preset + mode pair stays
 * `bumblebee` + `dark`, so a storefront that predates `theme` keeps the
 * Bumblebee dark look until it updates (decision 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('affiliate_branding')->where('theme', 'bumblebee-dark')->update(['theme' => 'black-gold']);
    }

    public function down(): void
    {
        DB::table('affiliate_branding')->where('theme', 'black-gold')->update(['theme' => 'bumblebee-dark']);
    }
};
