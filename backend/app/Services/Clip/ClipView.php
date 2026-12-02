<?php

namespace App\Services\Clip;

use App\Models\Clip;
use Carbon\CarbonImmutable;

/**
 * ADR-148 F4: the one status a clipper sees, derived from the lifecycle and the review axis.
 * Rejected and Unavailable win; a clip awaiting review shows In review even while it counts
 * (F4: a clipper's first clips always show In review). Held arrives with the spike rule (PR 5).
 */
final class ClipView
{
    /** @return array{status: string, counting_day: ?int, status_reason: ?string} */
    public static function of(Clip $clip, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $status = match (true) {
            $clip->status === ClipStatus::Rejected => 'rejected',
            $clip->status === ClipStatus::Unavailable => 'unavailable',
            $clip->awaitsReview() => 'in_review',
            $clip->status === ClipStatus::Final || $now->gte($clip->tracking_ends_at) => 'final',
            default => 'counting',
        };

        $day = (int) floor($clip->submitted_at->diffInDays($now, true)) + 1;

        return [
            'status' => $status,
            'counting_day' => in_array($status, ['counting', 'in_review'], true) ? min($day, ClipSubmissionService::TRACKING_DAYS) : null,
            'status_reason' => $status === 'rejected' ? $clip->reviews->last(fn ($r) => $r->decision === 'rejected')?->reject_reason : null,
        ];
    }
}
