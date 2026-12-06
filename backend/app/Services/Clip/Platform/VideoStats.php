<?php

namespace App\Services\Clip\Platform;

/**
 * One video at a 12-hour check: its view count, its caption (read for the hashtag check and
 * dropped, consent addendum C3) and, where the platform allows it, its like and comment counts
 * (TikTok's 2026-12-06 grant): a risk signal for review, never a reward input.
 */
final readonly class VideoStats
{
    public function __construct(
        public int $views,
        public string $caption,
        public ?int $likes = null,
        public ?int $comments = null,
    ) {}
}
