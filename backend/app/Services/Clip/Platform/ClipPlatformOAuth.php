<?php

namespace App\Services\Clip\Platform;

/**
 * ADR-148 2026-12-23 addendum, Y11: how a clipper's account on one platform is connected, kept
 * and let go. One implementation per platform; the connect flow (ClipperOAuthService), the token
 * store (PlatformTokenStore) and disconnect() name no platform. Reading videos stays on ClipPlatform.
 *
 * A refusal is ClipPlatformRefused; a timeout or outage is ClipPlatformUnavailable.
 */
interface ClipPlatformOAuth
{
    /** @return list<string> every scope the connect needs (M4: all of them, or nothing is kept) */
    public function scopes(): array;

    public function authorizeUrl(string $state): string;

    public function exchangeCode(string $code): PlatformTokens;

    /** @return array{external_id: string, display_name: ?string, avatar_url: ?string} the account the tokens belong to */
    public function account(PlatformTokens $tokens): array;

    public function refresh(string $refreshToken): PlatformTokens;

    /** Best-effort (M8): a failure is logged, never thrown. Called only through PlatformGrantRevoker. */
    public function revoke(string $accessToken, ?string $refreshToken = null): void;

    /** Whether one revoke ends every account the same login connected (Google), not only this one (TikTok). */
    public function revokeEndsEveryGrant(): bool;
}
