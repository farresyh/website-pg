<?php

namespace App\Services\Clip\Platform;

use App\Models\ClipperPlatformAccount;
use App\Services\Clip\ClipVideoLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Tests and local development only (ClipPlatformRegistry refuses it in production). Videos are
 * "published" into the cache under the connected account that owns them; a TikTok video's
 * posting time comes from its ID, as the real provider's does.
 */
final class FakeClipPlatform implements ClipPlatform
{
    public function __construct(private readonly string $platform) {}

    public static function publish(ClipperPlatformAccount $owner, string $videoId, string $caption, bool $isPublic = true, ?CarbonImmutable $postedAt = null, int $views = 0): void
    {
        Cache::forever(self::key($owner->platform, $videoId), [
            'account_id' => $owner->id,
            'caption' => $caption,
            'is_public' => $isPublic,
            'posted_at' => $postedAt?->toIso8601String(),
            'views' => $views,
        ]);
    }

    /** Change a published video: its views, caption or visibility. */
    public static function update(string $platform, string $videoId, array $changes): void
    {
        $key = self::key($platform, $videoId);
        Cache::forever($key, [...(array) Cache::get($key, []), ...$changes]);
    }

    public static function delete(string $platform, string $videoId): void
    {
        Cache::forget(self::key($platform, $videoId));
    }

    public function readVideos(ClipperPlatformAccount $account, array $videoIds): array
    {
        $out = [];
        foreach ($videoIds as $id) {
            $video = Cache::get(self::key($this->platform, $id));
            if (is_array($video) && $video['account_id'] === $account->id && $video['is_public']) {
                $out[$id] = new VideoStats((int) ($video['views'] ?? 0), $video['caption'], $video['likes'] ?? null, $video['comments'] ?? null);
            }
        }

        return $out;
    }

    public function findVideo(ClipperPlatformAccount $account, string $videoId): ?PlatformVideo
    {
        $video = Cache::get(self::key($this->platform, $videoId));
        if (! is_array($video) || $video['account_id'] !== $account->id) {
            return null;
        }

        $postedAt = $video['posted_at'] !== null
            ? CarbonImmutable::parse($video['posted_at'])
            : ($this->platform === 'tiktok' ? ClipVideoLink::tiktokPostedAt($videoId) : CarbonImmutable::now());

        return new PlatformVideo($videoId, $video['caption'], $video['is_public'], $postedAt);
    }

    private static function key(string $platform, string $videoId): string
    {
        return "clip-fake-video:{$platform}:{$videoId}";
    }
}
