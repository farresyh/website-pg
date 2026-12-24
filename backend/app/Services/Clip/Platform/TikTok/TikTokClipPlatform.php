<?php

namespace App\Services\Clip\Platform\TikTok;

use App\Models\ClipperPlatformAccount;
use App\Services\Clip\ClipVideoLink;
use App\Services\Clip\Platform\ClipPlatform;
use App\Services\Clip\Platform\PlatformTokenStore;
use App\Services\Clip\Platform\PlatformVideo;
use App\Services\Clip\Platform\VideoStats;

/**
 * ADR-148 PR 7: TikTok behind the ClipPlatform seam, read with the clipper's own token through
 * `/v2/video/query/` (which also proves ownership: another account's video is not returned).
 *
 * M2: it never returns "no videos" for a token problem (PlatformTokenStore::withToken), which the
 * 12-hour check would read as every clip missing and reverse.
 */
final class TikTokClipPlatform implements ClipPlatform
{
    public function __construct(
        private readonly TikTokApi $api,
        private readonly PlatformTokenStore $tokens,
    ) {}

    public function findVideo(ClipperPlatformAccount $account, string $videoId): ?PlatformVideo
    {
        $video = $this->query($account, [$videoId])[$videoId] ?? null;

        // `video.list` reads public videos only, so a returned video is public. Its posting time
        // comes from its ID (P3): no field beyond the consent's view count and caption is read.
        return $video === null ? null : new PlatformVideo($videoId, $video->caption, true, ClipVideoLink::tiktokPostedAt($videoId));
    }

    public function readVideos(ClipperPlatformAccount $account, array $videoIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($videoIds)), TikTokApi::QUERY_BATCH) as $batch) {
            $out += $this->query($account, $batch);
        }

        return $out;
    }

    /**
     * @param  list<string>  $videoIds
     * @return array<string, VideoStats>
     */
    private function query(ClipperPlatformAccount $account, array $videoIds): array
    {
        return $this->tokens->withToken($account, fn (string $token) => $this->api->queryVideos($token, $videoIds));
    }
}
