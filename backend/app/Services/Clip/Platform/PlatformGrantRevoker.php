<?php

namespace App\Services\Clip\Platform;

use App\Models\ClipperPlatformAccount;
use App\Services\Clip\ClipFingerprint;

/**
 * ADR-148 Y11: the one caller of ClipPlatformOAuth::revoke(). Google's revoke ends every grant of
 * that Google login to our project, so revoking one channel's token would silently end the other
 * channels connected with the same login (and Final their clips at the next access check). We
 * cannot tell which login a channel came from, so while the clipper has another channel connected,
 * or the channel belongs to another clipper, the token is only dropped, never revoked.
 */
final class PlatformGrantRevoker
{
    public function __construct(private readonly ClipPlatformRegistry $platforms) {}

    /** @param  string|null  $externalId  the account the token is for, when a connect was refused after reading it */
    public function revoke(int $clipperId, string $platform, string $accessToken, ?string $refreshToken, ?string $externalId = null): void
    {
        $oauth = $this->platforms->oauth($platform);
        if ($oauth === null || ($oauth->revokeEndsEveryGrant() && $this->othersConnected($clipperId, $platform, $externalId))) {
            return;
        }
        $oauth->revoke($accessToken, $refreshToken);
    }

    private function othersConnected(int $clipperId, string $platform, ?string $externalId): bool
    {
        return ClipperPlatformAccount::query()->connected()->where('platform', $platform)
            ->where(fn ($q) => $q->where('clipper_id', $clipperId)
                ->when($externalId !== null, fn ($q) => $q->orWhere('account_hmac', ClipFingerprint::of($platform, $externalId))))
            ->exists();
    }
}
