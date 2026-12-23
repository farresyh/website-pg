<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 2026-12-24 addendum (minimum views and cap per clip): the campaign's two limits, and
 * their copy frozen on each clip at submit (M4). 0 means no limit, which is what every existing
 * row was agreed under. M6: the Malaysian payout minimum goes from RM50 to RM20, unless an admin
 * has already changed it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['campaign_clip_terms', 'clips'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('min_views')->default(0)->after('rate_per_1k_sen');
                $table->unsignedInteger('max_per_clip_sen')->default(0)->after('min_views');
            });
        }

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedInteger('clip_payout_min_my_sen')->default(2000)->change();
        });
        DB::table('platform_settings')->where('clip_payout_min_my_sen', 5000)->update(['clip_payout_min_my_sen' => 2000]);
    }

    public function down(): void
    {
        DB::table('platform_settings')->where('clip_payout_min_my_sen', 2000)->update(['clip_payout_min_my_sen' => 5000]);
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedInteger('clip_payout_min_my_sen')->default(5000)->change();
        });

        foreach (['clips', 'campaign_clip_terms'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['min_views', 'max_per_clip_sen']);
            });
        }
    }
};
