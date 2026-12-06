<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 SEO/GEO addendum G3: PekanClip's launch, the first time sign-ups opened. Set once and
 * never cleared (PlatformSettings sets it); indexing, the sitemap and the pekangame.com footer
 * link follow it, not the sign-up switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->timestamp('clipper_launched_at')->nullable()->after('clipper_signups_open');
        });

        DB::table('platform_settings')->where('clipper_signups_open', true)->whereNull('clipper_launched_at')->update(['clipper_launched_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('platform_settings', fn (Blueprint $table) => $table->dropColumn('clipper_launched_at'));
    }
};
