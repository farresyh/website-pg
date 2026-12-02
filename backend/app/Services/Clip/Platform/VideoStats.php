<?php

namespace App\Services\Clip\Platform;

/**
 * One video at a 12-hour check: its view count and whether the caption still carries the
 * campaign hashtag. The caption itself is read by the provider and dropped (consent addendum C3).
 */
final readonly class VideoStats
{
    public function __construct(
        public int $views,
        public string $caption,
    ) {}
}
