<?php

namespace App\Services\Clip\Platform;

use Carbon\CarbonImmutable;

/** ADR-148 PR 7: a connected account's OAuth tokens, as the platform returned them. */
final readonly class PlatformTokens
{
    /**
     * @param  string|null  $refreshToken  null on a refresh that returned none: the stored one is kept (Y11, Google)
     * @param  CarbonImmutable|null  $refreshExpiresAt  null when the platform gives no expiry (Google)
     * @param  list<string>  $scopes  what the user actually granted (M4)
     * @param  string|null  $accountId  the account's ID when the token answer carries it (TikTok's `open_id`)
     */
    public function __construct(
        public string $accessToken,
        public CarbonImmutable $accessExpiresAt,
        public ?string $refreshToken,
        public ?CarbonImmutable $refreshExpiresAt,
        public array $scopes,
        public ?string $accountId = null,
    ) {}

    /** @return array<string, mixed> the columns on `clipper_platform_accounts` */
    public function columns(): array
    {
        return [
            'access_token' => $this->accessToken,
            'access_expires_at' => $this->accessExpiresAt,
            ...($this->refreshToken === null ? [] : ['refresh_token' => $this->refreshToken, 'refresh_expires_at' => $this->refreshExpiresAt]),
            'scopes' => implode(',', $this->scopes),
            'reauth_required_at' => null,
            // A connect or refresh the platform just accepted proves the access (Y4).
            'access_checked_at' => now(),
        ];
    }
}
