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

    public static function publish(ClipperPlatformAccount $owner, string $videoId, string $caption, bool $isPublic = true, ?CarbonImmutable $postedAt = null): void
    {
        Cache::forever(self::key($owner->platform, $videoId), [
            'account_id' => $owner->id,
            'caption' => $caption,
            'is_public' => $isPublic,
            'posted_at' => $postedAt?->toIso8601String(),
        ]);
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
