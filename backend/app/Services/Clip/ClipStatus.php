<?php

namespace App\Services\Clip;

/**
 * ADR-148 F4: a clip's lifecycle. Review is a separate axis (`clips.open_review_id`): a clip
 * keeps counting while it awaits review (decision 30). What a clipper sees is ClipView.
 *
 * - Tracking: inside its 30 days, earning (S9 credits only a tracking clip).
 * - Final: 30 days done, its count is final (PR 5).
 * - Unavailable: deleted, private or hashtag gone inside the 30 days; reversed, restorable (decision 34, PR 5).
 * - Rejected: by review; terminal, the video can never be resubmitted (decision 30).
 */
enum ClipStatus: string
{
    case Tracking = 'tracking';
    case Final = 'final';
    case Unavailable = 'unavailable';
    case Rejected = 'rejected';
}
