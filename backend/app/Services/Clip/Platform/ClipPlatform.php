<?php

namespace App\Services\Clip\Platform;

use App\Models\ClipperPlatformAccount;

/**
 * ADR-148 PR 4: the one seam between PekanClip and a video platform. A provider reads a video
 * with the connected account's own access, so "not this account's video" is null, never an
 * error (TikTok `/v2/video/query/` with the clipper's token; YouTube `channelId`, decision 23).
 */
interface ClipPlatform
{
    /** @throws ClipPlatformUnavailable */
    public function findVideo(ClipperPlatformAccount $account, string $videoId): ?PlatformVideo;
}
