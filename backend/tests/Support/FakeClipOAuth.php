<?php

namespace Tests\Support;

use App\Services\Clip\Platform\ClipPlatformOAuth;
use App\Services\Clip\Platform\ClipPlatformRefused;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformTokens;
use Carbon\CarbonImmutable;

/** Stands in for a second OAuth platform; records what the seam asked of it. */
final class FakeClipOAuth implements ClipPlatformOAuth
{
    /** Binds a registry that answers `$platform` with a new fake (the rest as configured). */
    public static function install(string $platform): self
    {
        $fake = new self;
        app()->instance(ClipPlatformRegistry::class, new class($platform, $fake) extends ClipPlatformRegistry
        {
            public function __construct(private readonly string $platform, private readonly FakeClipOAuth $fake) {}

            public function oauth(string $platform): ?ClipPlatformOAuth
            {
                return $platform === $this->platform ? $this->fake : parent::oauth($platform);
            }
        });

        return $fake;
    }

    /** @var list<string> */
    public array $grantedScopes = ['yt'];

    /** null: refresh works; 'gone': the grant is revoked (invalid_grant); 'refused': another refusal; 'down': the platform is unreachable */
    public ?string $refresh = null;

    /** @var list<string> */
    public array $refreshed = [];

    /** @var list<string> */
    public array $exchanged = [];

    /** @var list<string> */
    public array $revoked = [];

    public function scopes(): array
    {
        return ['yt'];
    }

    public function authorizeUrl(string $state): string
    {
        return 'https://accounts.example/auth?'.http_build_query(['state' => $state]);
    }

    public function exchangeCode(string $code): PlatformTokens
    {
        $this->exchanged[] = $code;

        return new PlatformTokens('access-1', CarbonImmutable::now()->addHour(), 'refresh-1', null, $this->grantedScopes);
    }

    public function account(PlatformTokens $tokens): array
    {
        return ['external_id' => 'UC-aina', 'display_name' => 'Aina Shorts', 'avatar_url' => null];
    }

    public function refresh(string $refreshToken): PlatformTokens
    {
        $this->refreshed[] = $refreshToken;
        match ($this->refresh) {
            'gone' => throw new ClipPlatformRefused('invalid_grant', accessGone: true),
            'refused' => throw new ClipPlatformRefused('invalid_client'),
            'down' => throw new ClipPlatformUnavailable('timeout'),
            default => null,
        };

        return new PlatformTokens('access-2', CarbonImmutable::now()->addHour(), null, null, ['yt']);
    }

    public function revoke(string $accessToken, ?string $refreshToken = null): void
    {
        $this->revoked[] = $accessToken;
    }

    public function revokeEndsEveryGrant(): bool
    {
        return false;
    }
}
