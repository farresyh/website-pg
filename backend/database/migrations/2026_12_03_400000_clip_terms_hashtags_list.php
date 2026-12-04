<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-148 PR 8 addendum G5 (founder, 2026-12-03): a campaign may require up to three hashtags,
 * every one in the caption. `hashtags` (a JSON list) replaces `hashtag`; each row keeps its tag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_clip_terms', function (Blueprint $table) {
            $table->json('hashtags')->nullable()->after('hashtag');
        });
        DB::table('campaign_clip_terms')->orderBy('id')->each(function (object $row) {
            DB::table('campaign_clip_terms')->where('id', $row->id)->update(['hashtags' => json_encode([$row->hashtag])]);
        });
        Schema::table('campaign_clip_terms', function (Blueprint $table) {
            $table->dropColumn('hashtag');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_clip_terms', function (Blueprint $table) {
            $table->string('hashtag', 50)->default('#PekanGame')->after('hashtags');
        });
        DB::table('campaign_clip_terms')->orderBy('id')->each(function (object $row) {
            DB::table('campaign_clip_terms')->where('id', $row->id)->update(['hashtag' => json_decode((string) $row->hashtags, true)[0] ?? '#PekanGame']);
        });
        Schema::table('campaign_clip_terms', function (Blueprint $table) {
            $table->dropColumn('hashtags');
        });
    }
};
