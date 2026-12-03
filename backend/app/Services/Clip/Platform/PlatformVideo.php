<?php

namespace App\Services\Clip\Platform;

use Carbon\CarbonImmutable;

/**
 * What a provider reads about one video at submit. The caption is used for the hashtag check
 * and dropped (consent addendum C3); views are read by the tracking job (PR 5), not here.
 */
final readonly class PlatformVideo
{
    public function __construct(
        public string $videoId,
        public string $caption,
        public bool $isPublic,
        public CarbonImmutable $postedAt,
    ) {}
}
