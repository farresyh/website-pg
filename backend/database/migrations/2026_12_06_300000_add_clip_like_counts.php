<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 2026-12-06 addendum (TikTok's like/comment grant, C6):
 * - each 12-hour check keeps the clip's like and comment counts beside its views, as a risk
 *   signal for review only (never a reward input), pruned with the snapshot within 30 days;
 * - one panel setting: a spike whose like rate reaches it is credited without a hold;
 * - the submit's ownership query now counts as a clip's first check (the grant's "once every
 *   12 hours"), so a clip never checked yet takes its submit time as its last check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clip_snapshots', function (Blueprint $table) {
            // Null when the platform gives none (YouTube, or a TikTok answer without them).
            $table->unsignedBigInteger('likes')->nullable()->after('views');
            $table->unsignedBigInteger('comments')->nullable()->after('likes');
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            // Basis points: 300 = 3.00% likes per view.
            $table->unsignedSmallInteger('clip_spike_like_pass_bp')->default(300);
        });

        DB::table('clips')->whereNull('last_checked_at')->update(['last_checked_at' => DB::raw('submitted_at')]);
    }

    public function down(): void
    {
        Schema::table('platform_settings', fn (Blueprint $table) => $table->dropColumn('clip_spike_like_pass_bp'));
        Schema::table('clip_snapshots', fn (Blueprint $table) => $table->dropColumn(['likes', 'comments']));
    }
};
