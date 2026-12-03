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
}
