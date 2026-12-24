<?php

namespace App\Services\Clip\Platform;

use App\Models\Clipper;
use App\Models\PlatformSettings;
use RuntimeException;

/**
 * Resolves the provider for a platform from `config/clip.php` (SupplierAdapterFactory's shape).
 * Null when the platform has no provider yet.
 */
class ClipPlatformRegistry
{
    public function for(string $platform): ?ClipPlatform
    {
        $driver = config("clip.drivers.{$platform}");

        return match ($driver) {
            null, '' => null,
            'fake' => app()->isProduction()
                ? throw new RuntimeException('The fake clip platform cannot run in production.')
                : new FakeClipPlatform($platform),
            'tiktok' => $platform === 'tiktok' ? app(TikTok\TikTokClipPlatform::class) : throw new RuntimeException("The tiktok driver serves only TikTok, not {$platform}."),
            'youtube' => $platform === 'youtube' ? app(YouTube\YouTubeClipPlatform::class) : throw new RuntimeException("The youtube driver serves only YouTube, not {$platform}."),
            default => throw new RuntimeException("Unknown clip platform driver [{$driver}] for {$platform}."),
        };
    }

    /**
     * Y10: the one answer to "may a clip or account of this platform come in now?". YouTube is open
     * to every clipper by the panel switch, and before that to a test clipper only (its two reviews
     * need a working demo). Clips already tracking do not ask: they are checked to their end.
     */
    public function isOpen(string $platform, ?Clipper $clipper = null): bool
    {
        return ($this->for($platform) !== null || $this->oauth($platform) !== null)
            && ($platform !== 'youtube' || $clipper?->is_test || PlatformSettings::current()->clip_youtube_open);
    }

    /**
     * Y11: how an account on the platform is connected, refreshed and revoked. Null where no real
     * provider is configured (the fake platform's accounts are made without OAuth).
     */
    public function oauth(string $platform): ?ClipPlatformOAuth
    {
        return match (config("clip.drivers.{$platform}")) {
            'tiktok' => $platform === 'tiktok' ? app(TikTok\TikTokApi::class) : null,
            'youtube' => $platform === 'youtube' ? app(YouTube\YouTubeApi::class) : null,
            default => null,
        };
    }
}
