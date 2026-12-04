<?php

namespace App\Services\Clip\Platform;

use Carbon\CarbonImmutable;

/** ADR-148 PR 7: a connected account's OAuth tokens, as the platform returned them. */
final readonly class PlatformTokens
{
    /** @param  list<string>  $scopes  what the user actually granted (M4) */
    public function __construct(
        public string $accessToken,
        public CarbonImmutable $accessExpiresAt,
        public string $refreshToken,
        public CarbonImmutable $refreshExpiresAt,
        public array $scopes,
    ) {}

    /** @return array<string, mixed> the columns on `clipper_platform_accounts` */
    public function columns(): array
    {
        return [
            'access_token' => $this->accessToken,
            'access_expires_at' => $this->accessExpiresAt,
            'refresh_token' => $this->refreshToken,
            'refresh_expires_at' => $this->refreshExpiresAt,
            'scopes' => implode(',', $this->scopes),
            'reauth_required_at' => null,
        ];
    }
}
