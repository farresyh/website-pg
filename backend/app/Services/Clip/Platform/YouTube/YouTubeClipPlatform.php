<?php

namespace App\Services\Clip\Platform\YouTube;

use App\Models\ClipperPlatformAccount;
use App\Services\Clip\Platform\ClipPlatform;
use App\Services\Clip\Platform\PlatformTokenStore;
use App\Services\Clip\Platform\PlatformVideo;
use App\Services\Clip\Platform\VideoStats;
use Carbon\CarbonImmutable;

/**
 * ADR-148 Y3: YouTube behind the ClipPlatform seam, read with the clipper's own token.
 *
 * Unlike TikTok's, this API returns other channels' videos and the owner's own private ones, so
 * the channel and the privacy status are checked here. The caption is the title and the
 * description (Y6). Token problems never read as "no videos" (M2, PlatformTokenStore::withToken).
 */
final class YouTubeClipPlatform implements ClipPlatform
{
    public function __construct(
        private readonly YouTubeApi $api,
        private readonly PlatformTokenStore $tokens,
    ) {}

    public function findVideo(ClipperPlatformAccount $account, string $videoId): ?PlatformVideo
    {
        $video = $this->own($account, [$videoId])[$videoId] ?? null;

        return $video === null ? null : new PlatformVideo($videoId, self::caption($video), self::isPublic($video), CarbonImmutable::parse($video['snippet']['publishedAt']));
    }

    public function readVideos(ClipperPlatformAccount $account, array $videoIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($videoIds)), YouTubeApi::QUERY_BATCH) as $batch) {
            foreach (array_filter($this->own($account, $batch), self::isPublic(...)) as $id => $video) {
                $stats = $video['statistics'] ?? [];
                $out[$id] = new VideoStats(
                    (int) ($stats['viewCount'] ?? 0),
                    self::caption($video),
                    isset($stats['likeCount']) ? (int) $stats['likeCount'] : null,
                    isset($stats['commentCount']) ? (int) $stats['commentCount'] : null,
                );
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $videoIds
     * @return array<string, array<string, mixed>> the connected channel's videos, by ID
     */
    private function own(ClipperPlatformAccount $account, array $videoIds): array
    {
        $videos = $this->tokens->withToken($account, fn (string $token) => $this->api->videos($token, $videoIds));

        return collect($videos)->filter(fn (array $v) => ($v['snippet']['channelId'] ?? null) === $account->external_id)->keyBy('id')->all();
    }

    /** @param  array<string, mixed>  $video */
    private static function isPublic(array $video): bool
    {
        return ($video['status']['privacyStatus'] ?? null) === 'public';
    }

    /** @param  array<string, mixed>  $video */
    private static function caption(array $video): string
    {
        return ($video['snippet']['title'] ?? '')."\n".($video['snippet']['description'] ?? '');
    }
}
