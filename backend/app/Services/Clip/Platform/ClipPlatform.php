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

    /**
     * The 12-hour check (decision 32): the account's own videos among `$videoIds`, keyed by
     * video ID. A video missing from the result was not returned (deleted, private, or no
     * longer the account's). The provider batches the calls (TikTok: 20 IDs per call).
     *
     * @param  list<string>  $videoIds
     * @return array<string, VideoStats>
     *
     * @throws ClipPlatformUnavailable the whole check is skipped, nothing changes
     */
    public function readVideos(ClipperPlatformAccount $account, array $videoIds): array;
}
