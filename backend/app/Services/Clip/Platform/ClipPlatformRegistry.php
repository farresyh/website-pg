<?php

namespace App\Services\Clip\Platform;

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
            default => throw new RuntimeException("Unknown clip platform driver [{$driver}] for {$platform}."),
        };
    }

    /**
     * Y11: how an account on the platform is connected, refreshed and revoked. Null where no real
     * provider is configured (the fake platform's accounts are made without OAuth).
     */
    public function oauth(string $platform): ?ClipPlatformOAuth
    {
        return match (config("clip.drivers.{$platform}")) {
            'tiktok' => $platform === 'tiktok' ? app(TikTok\TikTokApi::class) : null,
            default => null,
        };
    }
}
