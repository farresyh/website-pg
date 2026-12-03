<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 PR 4: connected platform accounts, submitted clips and their reviews.
 *
 * - A platform account and a video are unique by an HMAC of the platform's own ID (S7), so
 *   "one account, one clipper, ever" and "a video is submitted once" survive deleting the
 *   TikTok data at disconnect (2026-11-26 decision 5, consent addendum C11).
 * - A clip's lifecycle (`status`) and its review are separate: a clip keeps counting while it
 *   awaits review (decision 30). `open_review_id` points at the one open review, so
 *   "awaiting review" (S13's reserve) is an indexed column, not a scan of reviews.
 * - Reviews are append-only rows: a clip can be reviewed more than once (first clips or the
 *   sample at submit; past RM10 or a flag later, PR 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_clip_terms', function (Blueprint $table) {
            // Decision 30: a clip must be posted after the campaign first opened for clips.
            $table->timestamp('opened_at')->nullable()->after('is_open');
        });
        DB::table('campaign_clip_terms')->where('is_open', true)->whereNull('opened_at')->update(['opened_at' => DB::raw('updated_at')]);

        Schema::table('platform_settings', function (Blueprint $table) {
            // Decision 30 (a) and (d): panel settings.
            $table->unsignedTinyInteger('clip_review_first_n')->default(3);
            $table->unsignedTinyInteger('clip_review_sample_percent')->default(10);
        });

        Schema::create('clipper_platform_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clipper_id')->constrained('clippers')->restrictOnDelete();
            $table->string('platform', 16);
            $table->char('account_hmac', 64);
            // TikTok `display_name` (consent addendum C2: no username) or the YouTube channel title.
            $table->string('display_name', 100)->nullable();
            // Loaded from the platform's own URL, never stored as a file (C2).
            $table->string('avatar_url', 1000)->nullable();
            // The platform's ID, encrypted; deleted at disconnect, the HMAC stays.
            $table->text('external_id')->nullable();
            $table->timestamp('connected_at');
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'account_hmac']);
            $table->index(['clipper_id', 'platform']);
        });

        Schema::create('clips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clipper_id')->constrained('clippers')->restrictOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->restrictOnDelete();
            $table->foreignId('clipper_platform_account_id')->constrained('clipper_platform_accounts')->restrictOnDelete();
            $table->string('platform', 16);
            $table->char('video_hmac', 64)->unique();
            // Needed to query the clip every 12 hours; nulled with the rest of the TikTok data at disconnect.
            $table->string('video_id', 64)->nullable();
            $table->string('video_url', 500)->nullable();
            $table->timestamp('posted_at');
            // Decision 28: frozen when the clip enters tracking.
            $table->unsignedSmallInteger('rate_per_1k_sen');
            // ClipStatus: tracking, final, unavailable, rejected.
            $table->string('status', 16)->default('tracking');
            $table->timestamp('submitted_at');
            // Consent addendum C4: 30 days from submission.
            $table->timestamp('tracking_ends_at');
            // Decision 11, F5: the three required ticks, one timestamp.
            $table->timestamp('declared_at');
            $table->unsignedBigInteger('open_review_id')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamps();

            $table->index(['campaign_id', 'status']);
            $table->index(['clipper_id', 'submitted_at']);
            $table->index('clipper_platform_account_id');
            $table->index('open_review_id');
        });

        Schema::create('clip_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clip_id')->constrained('clips')->restrictOnDelete();
            // ClipReviewReason values that put the clip in the queue.
            $table->json('reasons');
            $table->timestamp('opened_at');
            // approved | rejected; null while open.
            $table->string('decision', 16)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('reject_reason', 500)->nullable();
            // Decision 12's evidence.
            $table->boolean('disclosure_label_seen')->nullable();
            $table->string('screenshot_path')->nullable();
            $table->timestamps();

            $table->index('clip_id');
            $table->index('decided_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clip_reviews');
        Schema::dropIfExists('clips');
        Schema::dropIfExists('clipper_platform_accounts');
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['clip_review_first_n', 'clip_review_sample_percent']);
        });
        Schema::table('campaign_clip_terms', function (Blueprint $table) {
            $table->dropColumn('opened_at');
        });
    }
};
