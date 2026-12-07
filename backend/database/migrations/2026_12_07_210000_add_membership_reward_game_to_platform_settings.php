<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The /membership comparison shows a saving as "≈ N free diamonds" in this
 * game's own packages (v3.1 design). Set in /admin/membership; the founder
 * chose Mobile Legends Malaysia (2026-12-07), filled in here when it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('membership_reward_game_id')->nullable();
        });

        $gameId = DB::table('games')->where('slug', 'mobile-legends-malaysia')->value('id');
        if ($gameId !== null) {
            DB::table('platform_settings')->update(['membership_reward_game_id' => $gameId]);
        }
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('membership_reward_game_id');
        });
    }
};
