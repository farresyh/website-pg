<?php

namespace Tests\Feature\Clip;

use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Services\Clip\ClipFingerprint;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\Platform\ClipAccountNeedsReconnect;
use App\Services\Clip\Platform\ClipPlatformOAuth;
use App\Services\Clip\Platform\ClipPlatformRefused;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\PlatformTokens;
use App\Services\Clip\Platform\PlatformTokenStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 2026-12-23 addendum, Y11: one connect seam for every platform. A second platform
 * (a fake standing in for YouTube) connects, refreshes and disconnects through the same code
 * as TikTok, with no platform named in it (T1–T3). TikTok's own behaviour stays covered by
 * TikTokClipPlatformTest.
 */
class PlatformConnectSeamTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private const NONCE = 'aina-tab-nonce-0001';

    private Clipper $clipper;

    private FakeOAuth $oauth;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 04:00:00'));
        config(['services.clippers.url' => 'https://clippers.test']);
        $this->oauth = new FakeOAuth;
        $oauth = $this->oauth;
        $this->app->instance(ClipPlatformRegistry::class, new class($oauth) extends ClipPlatformRegistry
        {
            public function __construct(private readonly FakeOAuth $fake) {}

            public function oauth(string $platform): ?ClipPlatformOAuth
            {
                return $platform === 'youtube' ? $this->fake : parent::oauth($platform);
            }
        });
        $this->clipper = $this->clipper();
    }

    public function test_a_second_platform_connects_through_the_same_routes_and_callback(): void
    {
        $this->actingAsClipper($this->clipper);
        $url = $this->postJson('/api/clipper/accounts/youtube/connect', ['nonce' => self::NONCE])->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $location = (string) $this->get("/api/clipper/oauth/youtube/callback?code=c1&state={$query['state']}")->headers->get('Location');
        $this->assertStringStartsWith('https://clippers.test/accounts?youtube=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $back);

        $this->postJson('/api/clipper/accounts/youtube/finish', ['code' => $back['youtube'], 'nonce' => self::NONCE])
            ->assertOk()->assertJsonPath('connected', 'youtube');

        $account = ClipperPlatformAccount::query()->sole();
        $this->assertSame(['youtube', 'UC-aina', 'Aina Shorts', 'access-1', 'refresh-1'], [$account->platform, $account->external_id, $account->display_name, $account->access_token, $account->refresh_token]);
        $this->assertNull($account->refresh_expires_at);
        $this->assertSame(ClipFingerprint::of('youtube', 'UC-aina'), $account->account_hmac);
        $this->assertSame(['c1'], $this->oauth->exchanged);
    }

    public function test_a_tiktok_state_cannot_finish_a_youtube_connect(): void
    {
        config(['clip.drivers.tiktok' => 'tiktok', 'services.tiktok' => ['client_key' => 'ck', 'client_secret' => 'cs', 'redirect_uri' => 'https://api.test/cb']]);
        $this->actingAsClipper($this->clipper);
        parse_str((string) parse_url($this->postJson('/api/clipper/accounts/tiktok/connect', ['nonce' => self::NONCE])->json('url'), PHP_URL_QUERY), $query);

        $this->get("/api/clipper/oauth/youtube/callback?code=c1&state={$query['state']}")
            ->assertRedirect('https://clippers.test/accounts?error=connect_expired');
    }

    public function test_a_missing_scope_is_refused_and_the_grant_revoked(): void
    {
        $this->oauth->grantedScopes = [];
        $this->actingAsClipper($this->clipper);
        parse_str((string) parse_url($this->postJson('/api/clipper/accounts/youtube/connect', ['nonce' => self::NONCE])->json('url'), PHP_URL_QUERY), $query);
        parse_str((string) parse_url((string) $this->get("/api/clipper/oauth/youtube/callback?code=c1&state={$query['state']}")->headers->get('Location'), PHP_URL_QUERY), $back);

        $this->postJson('/api/clipper/accounts/youtube/finish', ['code' => $back['youtube'], 'nonce' => self::NONCE])
            ->assertStatus(422)->assertJsonPath('reason', 'scope_missing');
        $this->assertSame(['access-1'], $this->oauth->revoked);
        $this->assertSame(0, ClipperPlatformAccount::query()->count());
    }

    public function test_an_unknown_platform_has_no_connect_route_and_an_unconfigured_one_is_closed(): void
    {
        $this->actingAsClipper($this->clipper);
        $this->postJson('/api/clipper/accounts/instagram/connect', ['nonce' => self::NONCE])->assertNotFound();
        $this->get('/api/clipper/oauth/instagram/callback?code=c1&state=x')->assertNotFound();

        config(['clip.drivers.tiktok' => null]);
        $this->postJson('/api/clipper/accounts/tiktok/connect', ['nonce' => self::NONCE])->assertStatus(422)->assertJsonPath('reason', 'platform_unavailable');
    }

    /** T1: disconnect revokes at the account's own platform, whichever it is. */
    public function test_disconnect_revokes_through_the_platforms_oauth(): void
    {
        $account = $this->youtubeAccount();

        app(ClipperPlatformAccountService::class)->disconnect($account);

        $this->assertSame(['access-1'], $this->oauth->revoked);
        $this->assertNull($account->refresh()->access_token);
    }

    /** Y11: Google neither rotates its refresh token nor dates it; a refresh keeps the old one. */
    public function test_a_refresh_with_no_new_refresh_token_keeps_the_old_one(): void
    {
        $account = $this->youtubeAccount(expiresAt: now()->subMinute());

        $this->assertSame('access-2', app(PlatformTokenStore::class)->accessToken($account));

        $account->refresh();
        $this->assertSame(['access-2', 'refresh-1', null], [$account->access_token, $account->refresh_token, $account->refresh_expires_at]);
    }

    public function test_a_refused_refresh_asks_for_a_reconnect(): void
    {
        $this->oauth->refuseRefresh = true;
        $account = $this->youtubeAccount(expiresAt: now()->subMinute());

        try {
            app(PlatformTokenStore::class)->accessToken($account);
            $this->fail('Expected a reconnect.');
        } catch (ClipAccountNeedsReconnect) {
        }
        $this->assertNotNull($account->refresh()->reauth_required_at);
    }

    private function youtubeAccount(?Carbon $expiresAt = null): ClipperPlatformAccount
    {
        $account = $this->connect($this->clipper, 'youtube', 'UC-aina');
        $account->forceFill(['access_token' => 'access-1', 'access_expires_at' => $expiresAt ?? now()->addHour(), 'refresh_token' => 'refresh-1', 'refresh_expires_at' => null, 'scopes' => 'yt'])->save();

        return $account;
    }
}

/** Stands in for a second OAuth platform; records what the seam asked of it. */
final class FakeOAuth implements ClipPlatformOAuth
{
    /** @var list<string> */
    public array $grantedScopes = ['yt'];

    public bool $refuseRefresh = false;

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
        if ($this->refuseRefresh) {
            throw new ClipPlatformRefused('invalid_grant');
        }

        return new PlatformTokens('access-2', CarbonImmutable::now()->addHour(), null, null, ['yt']);
    }

    public function revoke(string $token): void
    {
        $this->revoked[] = $token;
    }
}
