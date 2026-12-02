<?php

namespace App\Services\Clipper;

/**
 * ADR-148 decision 19: the clip rules a clipper accepts at sign-up. Bump VERSION when the
 * published Terms change; each acceptance row keeps the version and the time.
 */
final class ClipperTerms
{
    /** 2: TikTok consent addendum (2026-12-02): MY/ID only, 30 days from submission, no paid promotion. */
    public const VERSION = 2;
}
