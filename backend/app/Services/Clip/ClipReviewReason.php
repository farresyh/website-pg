<?php

namespace App\Services\Clip;

/**
 * ADR-148 decision 30: why a clip is in the review queue. PR 4 opens the two decided at
 * submit; PR 5 adds past-RM10 earnings and the decision 33 / consent addendum C5 flags.
 */
enum ClipReviewReason: string
{
    /** (a) one of the clipper's first N clips (panel setting). */
    case FirstClips = 'first_clips';
    /** (d) the random sample of the rest (panel setting, percent). */
    case Sample = 'sample';
}
