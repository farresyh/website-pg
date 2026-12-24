<?php

namespace App\Services\Clip;

/**
 * ADR-148 decision 30: why a clip is in the review queue. A clip has at most one open review;
 * a new reason joins it.
 */
enum ClipReviewReason: string
{
    /** (a) one of the clipper's first N clips (panel setting). */
    case FirstClips = 'first_clips';
    /** (d) the random sample of the rest (panel setting, percent). */
    case Sample = 'sample';
    /** (b) past the earnings threshold (panel setting), once per clip. */
    case Earnings = 'earnings';
    /** Consent addendum C5: one check would credit more than the spike threshold; the clip is held. */
    case Spike = 'spike';
    /** Decision 33: views fell more than 10% from the counted figure. */
    case Drop = 'drop';
    /** Decision 33: gone, private or without its hashtag at one check (two in a row makes it unavailable). */
    case Missing = 'missing';
    /** Y7: the platform says the paid promotion box is off, once per clip. */
    case Disclosure = 'disclosure';
    /** Decision 11: an admin's spot check of a clip outside the queue. */
    case SpotCheck = 'spot_check';
}
