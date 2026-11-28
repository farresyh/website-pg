<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-150 decision 10, contract step: `theme` is the only theme field.
 * Every reader moved to it in release #897; the old pair goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_branding', function (Blueprint $table) {
            $table->dropColumn(['theme_preset', 'theme_mode']);
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_branding', function (Blueprint $table) {
            $table->string('theme_preset')->default('default')->after('theme');
            $table->string('theme_mode')->default('light')->after('theme_preset');
        });
        // Back to the old pair: a dark theme as Cyber Bumblebee dark, the only dark pair there was.
        DB::table('affiliate_branding')->whereIn('theme', ['black-gold', 'midnight-cobalt', 'crimson-night'])->update(['theme_preset' => 'bumblebee', 'theme_mode' => 'dark']);
        DB::table('affiliate_branding')->whereNotIn('theme', ['black-gold', 'midnight-cobalt', 'crimson-night'])->update(['theme_preset' => DB::raw('theme')]);
    }
};
