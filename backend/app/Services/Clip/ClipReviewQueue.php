<?php

namespace App\Services\Clip;

use App\Models\Clip;
use App\Models\ClipReview;

/**
 * ADR-148 decision 30: puts a clip in the review queue. A clip has at most one open review
 * (`clips.open_review_id`); a further reason joins it. Callers hold the clip's row lock.
 */
final class ClipReviewQueue
{
    public static function open(Clip $clip, ClipReviewReason $reason): void
    {
        $review = $clip->open_review_id === null ? null : ClipReview::query()->find($clip->open_review_id);
        if ($review !== null) {
            if (! in_array($reason->value, $review->reasons, true)) {
                $review->forceFill(['reasons' => [...$review->reasons, $reason->value]])->save();
            }

            return;
        }

        $review = (new ClipReview)->forceFill(['clip_id' => $clip->id, 'reasons' => [$reason->value], 'opened_at' => now()]);
        $review->save();
        $clip->forceFill(['open_review_id' => $review->id])->save();
    }

    /** Decision 30 (b) fires once per clip, whether or not that review is still open. */
    public static function everOpened(Clip $clip, ClipReviewReason $reason): bool
    {
        return ClipReview::query()->where('clip_id', $clip->id)->whereJsonContains('reasons', $reason->value)->exists();
    }
}
