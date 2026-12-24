<?php

namespace App\Services\Clip\Platform;

use Carbon\CarbonImmutable;

/**
 * What a provider reads about one video at submit. The caption is used for the hashtag check
 * and dropped (consent addendum C3); views are read by the tracking job (PR 5), not here.
 * The length (Y5) and the paid promotion box (Y7) are null where the platform does not say (TikTok).
 */
final readonly class PlatformVideo
{
    public function __construct(
        public string $videoId,
        public string $caption,
        public bool $isPublic,
        public CarbonImmutable $postedAt,
        public ?int $durationSeconds = null,
        public ?bool $paidPromotion = null,
    ) {}
}
