<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 PR 5: view tracking and clip credits.
 *
 * - `clips.counted_views` is the highest view count read so far (decision 33); credits are a
 *   target computed from it (S9), so no remainder or running total is stored.
 * - `clip_snapshots` keeps each 12-hour check (time, views, whether the hashtag was there;
 *   consent addendum C3) and is pruned after 30 days (decision 43).
 * - The ledger index serves "budget used" and "net credited" (S11): the clip credits and
 *   reversals carry `reference_type = 'clip'`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clips', function (Blueprint $table) {
            $table->unsignedBigInteger('counted_views')->default(0)->after('rate_per_1k_sen');
            $table->timestamp('last_checked_at')->nullable()->after('tracking_ends_at');
            // Consecutive checks where the clip was gone, private or without its hashtag (decision 34).
            $table->unsignedTinyInteger('missing_checks')->default(0)->after('last_checked_at');
            // Consent addendum C5: a spike holds new credit until an admin clears it.
            $table->timestamp('held_at')->nullable()->after('missing_checks');
            $table->timestamp('unavailable_at')->nullable()->after('held_at');

            $table->index(['status', 'last_checked_at']);
        });

        Schema::create('clip_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clip_id')->constrained('clips')->restrictOnDelete();
            $table->timestamp('checked_at');
            // Null when the platform did not return the clip (deleted, private, not the owner's).
            $table->unsignedBigInteger('views')->nullable();
            $table->boolean('hashtag_present')->nullable();
            $table->timestamps();

            $table->index(['clip_id', 'id']);
            $table->index('checked_at');
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->index(['owner_type', 'reference_type', 'reference_id']);
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            // Decision 30 (b): a clip past this many sen earned goes to review once.
            $table->unsignedInteger('clip_review_earnings_sen')->default(1000);
            // Consent addendum C5: one check crediting more than this holds the clip.
            $table->unsignedInteger('clip_spike_hold_sen')->default(2000);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['clip_review_earnings_sen', 'clip_spike_hold_sen']);
        });
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex(['owner_type', 'reference_type', 'reference_id']);
        });
        Schema::dropIfExists('clip_snapshots');
        Schema::table('clips', function (Blueprint $table) {
            $table->dropIndex(['status', 'last_checked_at']);
            $table->dropColumn(['counted_views', 'last_checked_at', 'missing_checks', 'held_at', 'unavailable_at']);
        });
    }
};
