<?php

namespace App\Services\Clip;

use App\Models\Clip;

/**
 * ADR-148 F4: one clip as the clipper sees it (My clips, Overview, a campaign's "Your clips").
 * The one shape, so the three lists never drift. Load `campaign.clipTerms`, `platformAccount` and
 * `reviews` first.
 */
final class ClipRow
{
    public const WITH = ['campaign.clipTerms:id,campaign_id,title,cover_image_url', 'platformAccount:id,display_name', 'reviews'];

    /** @return array<string, mixed> */
    public static function present(Clip $clip, int $earnedSen): array
    {
        $view = ClipView::of($clip);

        return [
            'id' => $clip->id,
            'campaign' => ['id' => $clip->campaign_id, 'title' => $clip->campaign->clipTerms?->title, 'cover_image_url' => $clip->campaign->clipTerms?->cover_image_url],
            'platform' => $clip->platform,
            'account' => $clip->platformAccount->display_name,
            'video_url' => $clip->video_url,
            'submitted_at' => $clip->submitted_at->toISOString(),
            'tracking_ends_at' => $clip->tracking_ends_at->toISOString(),
            // F4: the counted (highest) views, null once deleted at disconnect (C7), and what the
            // clip earned net of reversals.
            'counted_views' => $clip->counted_views,
            // M7: the clip's own frozen limits (0 = none), so RM0.00 below the minimum explains itself.
            'min_views' => $clip->min_views,
            'max_per_clip_sen' => $clip->max_per_clip_sen,
            'earned_sen' => $earnedSen,
            ...$view,
            'review_note' => in_array($view['status'], ['in_review', 'held'], true) ? self::reviewNote($clip) : null,
            // G7: the day an unavailable clip went missing, for "gone on day N".
            'unavailable_day' => $view['status'] === 'unavailable' && $clip->unavailable_at !== null
                ? min((int) floor($clip->submitted_at->diffInDays($clip->unavailable_at, true)) + 1, ClipSubmissionService::TRACKING_DAYS)
                : null,
        ];
    }

    /**
     * Y24: why the clip is in review, only where the clipper may know: the box they can tick now,
     * or their first clips (a published rule). Any other reason stays unnamed, so nobody learns
     * to stay under a fraud check.
     */
    private static function reviewNote(Clip $clip): ?string
    {
        $review = $clip->reviews->firstWhere('id', $clip->open_review_id);
        if ($review?->label_asked_at !== null) {
            return ClipReviewReason::Disclosure->value; // Y26: a reviewer asked for it
        }
        $reasons = $review->reasons ?? [];

        return collect([ClipReviewReason::Disclosure, ClipReviewReason::FirstClips])
            ->first(fn (ClipReviewReason $r) => in_array($r->value, $reasons, true))?->value;
    }
}
