<?php

namespace App\Services\Clip;

/**
 * ADR-148 S7: a one-way code of a platform's own ID (a TikTok `open_id`, a YouTube channel,
 * a video), so uniqueness outlives the platform data we delete at disconnect.
 *
 * ponytail: keyed by APP_KEY. Rotating APP_KEY changes every fingerprint; a rotation must
 * rehash `clipper_platform_accounts.account_hmac` and `clips.video_hmac` from the old key.
 */
final class ClipFingerprint
{
    public static function of(string $platform, string $id): string
    {
        return hash_hmac('sha256', $platform.':'.$id, 'pekanclip-fingerprint:'.config('app.key'));
    }
}
