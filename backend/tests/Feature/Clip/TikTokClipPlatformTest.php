<?php

namespace Tests\Feature\Clip;

use App\Jobs\SendClipReviewEmailJob;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipFingerprint;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\ClipStatus;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\ClipAccountNeedsReconnect;
use App\Services\Clip\Platform\ClipPlatformRefused;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\TikTok\TikTokApi;
use App\Services\Clip\Platform\TikTok\TikTokClipPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Lottery;
use Illuminate\Testing\TestResponse;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 7: TikTok behind the ClipPlatform seam (consent addendum C2/C3) and the Login Kit
 * connect. M2: a token problem never reads as "video missing"; M3: refresh rotates and is
 * stored; M4: both scopes or nothing.
 */
class TikTokClipPlatformTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private const NONCE = 'aina-tab-nonce-0001';

    private const TOKEN = 'https://open.tiktokapis.com/v2/oauth/token/';

    private const QUERY = 'https://open.tiktokapis.com/v2/video/query/*';

    private const USER = 'https://open.tiktokapis.com/v2/user/info/*';

    private const REVOKE = 'https://open.tiktokapis.com/v2/oauth/revoke/';

    private Clipper $clipper;

    private ClipperPlatformAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-04 04:00:00'));
        config([
            'clip.drivers.tiktok' => 'tiktok',
            'services.tiktok' => ['client_key' => 'ck', 'client_secret' => 'cs', 'redirect_uri' => 'https://api.test/api/clipper/oauth/tiktok/callback'],
            'services.clippers.url' => 'https://clippers.test',
        ]);
        Bus::fake([SendClipReviewEmailJob::class]);
        Lottery::alwaysLose();
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0]);
        $this->clipper = $this->clipper();
        $this->account = $this->connect($this->clipper, 'tiktok', 'open-1');
        $this->account->forceFill([
            'access_token' => 'access-1', 'access_expires_at' => now()->addHours(2),
            'refresh_token' => 'refresh-1', 'refresh_expires_at' => now()->addDays(180), 'scopes' => 'user.info.basic,video.list',
        ])->save();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    /** @param  array<string, array{0: int, 1: string}>  $videos  id => [views, caption] */
    private static function videos(array $videos): array
    {
        return ['data' => ['videos' => array_map(fn ($id, $v) => ['id' => (string) $id, 'view_count' => $v[0], 'video_description' => $v[1]] + (isset($v[2]) ? ['like_count' => $v[2], 'comment_count' => $v[3]] : []), array_keys($videos), $videos)], 'error' => ['code' => 'ok', 'message' => '']];
    }

    private static function tokens(string $suffix): array
    {
        return ['access_token' => "access-{$suffix}", 'expires_in' => 7200, 'refresh_token' => "refresh-{$suffix}", 'refresh_expires_in' => 15_552_000, 'open_id' => 'open-1', 'scope' => 'user.info.basic,video.list', 'token_type' => 'Bearer'];
    }

    private function platform(): TikTokClipPlatform
    {
        return app(TikTokClipPlatform::class);
    }

    public function test_it_reads_only_the_granted_fields_in_batches_of_twenty(): void
    {
        Http::fake([self::QUERY => fn (Request $r) => Http::response(self::videos(array_fill_keys($r['filters']['video_ids'], [10, '#PekanGame', 3, 1])))]);
        $ids = array_map(fn ($i) => (string) (7_000_000 + $i), range(1, 25));

        $stats = $this->platform()->readVideos($this->account, $ids);

        $this->assertCount(25, $stats);
        $this->assertSame([10, 3, 1], [$stats['7000001']->views, $stats['7000001']->likes, $stats['7000001']->comments]);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fields=id%2Cview_count%2Clike_count%2Ccomment_count%2Cvideo_description')
            && $r->hasHeader('Authorization', 'Bearer access-1') && count($r['filters']['video_ids']) <= 20);
    }

    public function test_a_rejected_token_is_refreshed_once_and_the_rotated_pair_is_stored(): void
    {
        Http::fake([
            self::QUERY => Http::sequence()
                ->push(['error' => ['code' => 'access_token_invalid', 'message' => 'refresh']], 401)
                ->push(self::videos(['71' => [500, '#PekanGame']])),
            self::TOKEN => Http::response(self::tokens('2')),
        ]);

        $this->assertSame(500, $this->platform()->readVideos($this->account, ['71'])['71']->views);

        $this->account->refresh();
        $this->assertSame(['access-2', 'refresh-2'], [$this->account->access_token, $this->account->refresh_token]);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'refresh-1');
    }

    public function test_an_expiring_token_is_refreshed_before_the_call(): void
    {
        $this->account->forceFill(['access_expires_at' => now()->addMinute()])->save();
        Http::fake([self::TOKEN => Http::response(self::tokens('2')), self::QUERY => Http::response(self::videos([]))]);

        $this->platform()->readVideos($this->account, ['71']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'video/query') && $r->hasHeader('Authorization', 'Bearer access-2'));
    }

    /**
     * Security review 2026-12-06: a disconnect that commits while a refresh is out must not get
     * the new tokens written back (Privacy §4, TikTok's grant: deleted at once). The new token
     * is revoked instead.
     */
    public function test_a_refresh_finishing_after_a_disconnect_is_revoked_not_stored(): void
    {
        $this->account->forceFill(['access_expires_at' => now()->addMinute()])->save();
        Http::fake([
            self::TOKEN => function () {
                app(ClipperPlatformAccountService::class)->disconnect($this->account->fresh());

                return Http::response(self::tokens('2'));
            },
            self::REVOKE => Http::response([]),
        ]);

        try {
            $this->platform()->readVideos($this->account, ['71']);
            $this->fail('expected a reconnect');
        } catch (ClipAccountNeedsReconnect) {
        }

        $account = $this->account->refresh();
        $this->assertSame([null, null], [$account->access_token, $account->refresh_token]);
        Http::assertSent(fn (Request $r) => $r->url() === self::REVOKE && $r['token'] === 'access-2');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'video/query'));
    }

    public function test_a_token_another_worker_already_replaced_is_not_refreshed_again(): void
    {
        // Another worker refreshed between our call and our retry: TikTok has rotated refresh-1 away,
        // so a second refresh here would fail and disconnect the clipper for nothing.
        Http::fake([self::TOKEN => Http::response(['error' => 'invalid_grant'], 400)]);
        Http::fake([self::QUERY => function (Request $r) {
            static $calls = 0;
            if (++$calls === 1) {
                $this->account->forceFill(['access_token' => 'access-other', 'refresh_token' => 'refresh-other'])->save();

                return Http::response(['error' => ['code' => 'access_token_invalid']], 401);
            }

            return Http::response(self::videos(['71' => [5, '#PekanGame']]));
        }]);

        $this->assertSame(5, $this->platform()->readVideos($this->account, ['71'])['71']->views);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::TOKEN);
        $this->assertNull($this->account->refresh()->reauth_required_at);
    }

    public function test_a_refused_refresh_pauses_the_account_and_never_reverses_its_clips(): void
    {
        $campaign = $this->openCampaign();
        $this->travel(1)->hours();
        $id = $this->tiktokId(now()->toImmutable()->subMinutes(5));
        Http::fake([self::QUERY => Http::response(self::videos([$id => [5_000, 'Savage #PekanGame']]))]);
        $clip = app(ClipSubmissionService::class)->submit($this->clipper, $campaign, $this->tiktokLink($id), true);
        $clip->forceFill(['last_checked_at' => now()->subHours(12)])->save(); // due, the token still fresh
        app(ClipTrackingService::class)->run();
        $this->assertSame(1_000, app(ClipCreditService::class)->netCreditedSen($clip->id));

        // The clipper revoked us on TikTok: every call is refused, the refresh too.
        $this->swapHttp();
        Http::fake([
            self::QUERY => Http::response(['error' => ['code' => 'access_token_invalid']], 401),
            self::TOKEN => Http::response(['error' => 'invalid_grant', 'error_description' => 'revoked'], 400),
        ]);
        foreach ([12, 12, 12] as $hours) {
            $this->travel($hours)->hours();
            app(ClipTrackingService::class)->run();
        }

        $clip->refresh();
        $this->assertNotNull($this->account->refresh()->reauth_required_at);
        $this->assertSame(ClipStatus::Tracking, $clip->status);
        $this->assertSame(0, $clip->missing_checks);
        $this->assertSame(1_000, app(ClipCreditService::class)->netCreditedSen($clip->id));

        // A submission on it asks for a reconnect, without calling TikTok.
        $this->expectExceptionObject(new ClipRefused('reconnect_required', 'Reconnect your account, then try again.'));
        app(ClipSubmissionService::class)->submit($this->clipper, $campaign, $this->tiktokLink($this->tiktokId(now()->toImmutable())), true);
    }

    public function test_a_tiktok_error_code_with_a_200_is_never_read_as_no_videos(): void
    {
        Http::fake([self::QUERY => Http::response(['data' => ['videos' => []], 'error' => ['code' => 'internal_error']])]);

        $this->expectException(ClipPlatformUnavailable::class);
        $this->platform()->readVideos($this->account, ['71']);
    }

    public function test_a_reconnect_stores_new_tokens_and_clears_the_reauth_flag(): void
    {
        $this->account->forceFill(['reauth_required_at' => now()])->save();
        $state = $this->startConnect();
        Http::fake([
            self::TOKEN => Http::response(self::tokens('9')),
            self::USER => Http::response(['data' => ['user' => ['open_id' => 'open-1', 'display_name' => 'Aina Clips', 'avatar_url' => 'https://p16.tiktokcdn.com/a.jpg']], 'error' => ['code' => 'ok']]),
        ]);

        $this->finishConnect($state)->assertOk()->assertJsonPath('connected', 'tiktok');

        $this->account->refresh();
        $this->assertSame(['access-9', 'refresh-9', 'Aina Clips', null], [$this->account->access_token, $this->account->refresh_token, $this->account->display_name, $this->account->reauth_required_at]);
        $this->assertSame(1, ClipperPlatformAccount::query()->count());
    }

    public function test_connect_needs_both_scopes_and_revokes_a_partial_grant(): void
    {
        $state = $this->startConnect();
        Http::fake([self::TOKEN => Http::response([...self::tokens('9'), 'open_id' => 'open-2', 'scope' => 'user.info.basic']), self::REVOKE => Http::response([])]);

        $this->finishConnect($state)->assertStatus(422)->assertJsonPath('reason', 'scope_missing');

        $this->assertSame(1, ClipperPlatformAccount::query()->count());
        Http::assertSent(fn (Request $r) => $r->url() === self::REVOKE && $r['token'] === 'access-9');
    }

    public function test_an_account_of_another_clipper_is_refused_and_revoked(): void
    {
        $other = $this->clipper('Budi');
        $this->actingAsClipper($other);
        $state = $this->getConnectState();
        Http::fake([
            self::TOKEN => Http::response(self::tokens('9')), // open-1 belongs to Aina
            self::USER => Http::response(['data' => ['user' => ['display_name' => 'x']], 'error' => ['code' => 'ok']]),
            self::REVOKE => Http::response([]),
        ]);

        $this->finishConnect($state)->assertStatus(422)->assertJsonPath('reason', 'account_taken');
        $this->assertSame(0, ClipperPlatformAccount::query()->where('clipper_id', $other->id)->count());
        Http::assertSent(fn (Request $r) => $r->url() === self::REVOKE);
    }

    public function test_a_state_is_single_use_a_repeated_callback_gets_the_same_answer_and_a_forged_one_does_nothing(): void
    {
        $state = $this->startConnect();
        Http::fake([self::TOKEN => Http::response(self::tokens('9')), self::USER => Http::response(['data' => ['user' => []], 'error' => ['code' => 'ok']])]);

        $first = $this->get("/api/clipper/oauth/tiktok/callback?code=c1&state={$state}")->headers->get('Location');
        $this->assertStringStartsWith('https://clippers.test/accounts?tiktok=', $first);
        // Live Sandbox test 2026-12-03: the browser hit the callback twice; the second hit must
        // not show "expired" over a connection that worked.
        $this->get("/api/clipper/oauth/tiktok/callback?code=c1&state={$state}")->assertRedirect($first);
        $this->postJson('/api/clipper/accounts/tiktok/finish', ['code' => self::connectCode($first), 'nonce' => self::NONCE])->assertOk();
        $this->postJson('/api/clipper/accounts/tiktok/finish', ['code' => self::connectCode($first), 'nonce' => self::NONCE])
            ->assertStatus(422)->assertJsonPath('reason', 'connect_expired');
        $this->travel(3)->minutes();
        $this->get("/api/clipper/oauth/tiktok/callback?code=c1&state={$state}")->assertRedirect('https://clippers.test/accounts?error=connect_expired');
        $this->get('/api/clipper/oauth/tiktok/callback?code=c1&state=forged')->assertRedirect('https://clippers.test/accounts?error=connect_expired');
        Http::assertSentCount(2);
    }

    /**
     * Security review 2026-12-06 (connect CSRF): Budi starts a connect and sends the TikTok link to
     * Aina. She approves on TikTok, the callback lands in her browser, and her tab finishes it as
     * herself: refused, nothing is exchanged with TikTok, and her TikTok is not tied to Budi.
     */
    public function test_a_connect_link_sent_to_someone_else_connects_nothing(): void
    {
        $budi = $this->clipper('Budi');
        $this->actingAsClipper($budi);
        $state = $this->getConnectState('budi-tab-nonce-0001');
        Http::fake();

        $this->actingAsClipper($this->clipper); // Aina's own tab and session, her own nonce
        $this->finishConnect($state)->assertStatus(422)->assertJsonPath('reason', 'connect_expired');

        Http::assertNothingSent();
        $this->assertSame(0, ClipperPlatformAccount::query()->where('clipper_id', $budi->id)->count());
    }

    public function test_finishing_needs_the_nonce_of_the_tab_that_started(): void
    {
        $state = $this->startConnect();
        Http::fake();

        $this->finishConnect($state, 'another-tab-nonce-01')->assertStatus(422)->assertJsonPath('reason', 'connect_expired');
        Http::assertNothingSent();
    }

    public function test_connect_is_closed_where_tiktok_is_not_configured(): void
    {
        config(['clip.drivers.tiktok' => null]);
        $this->actingAsClipper($this->clipper);

        $this->postJson('/api/clipper/accounts/tiktok/connect', ['nonce' => self::NONCE])->assertStatus(422)->assertJsonPath('reason', 'platform_unavailable');
    }

    public function test_the_authorize_url_asks_for_exactly_the_consented_scopes(): void
    {
        $this->actingAsClipper($this->clipper);
        $url = $this->postJson('/api/clipper/accounts/tiktok/connect', ['nonce' => self::NONCE])->assertOk()->json('url');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://www.tiktok.com/v2/auth/authorize/', $url);
        $this->assertSame(['ck', 'user.info.basic,video.list', 'code', 'https://api.test/api/clipper/oauth/tiktok/callback'], [$query['client_key'], $query['scope'], $query['response_type'], $query['redirect_uri']]);
        $this->assertSame(ClipFingerprint::of('tiktok', 'open-1'), $this->account->refresh()->account_hmac);
    }

    /** Y4: only `invalid_grant`, in either of TikTok's error shapes, means the grant is gone. */
    public function test_only_invalid_grant_reads_as_access_gone(): void
    {
        $api = app(TikTokApi::class);
        foreach ([
            [Http::response(['error' => 'invalid_grant', 'error_description' => 'revoked']), true],
            [Http::response(['error' => 'invalid_grant', 'error_description' => 'revoked'], 400), true],
            [Http::response(['error' => 'invalid_client', 'error_description' => 'bad key']), false],
            [Http::response(['error' => 'invalid_client'], 401), false],
        ] as $i => [$answer, $gone]) {
            $this->swapHttp();
            Http::fake([self::TOKEN => $answer]);
            try {
                $api->refresh('refresh-1');
                $this->fail("case {$i}: expected a refusal");
            } catch (ClipPlatformRefused $e) {
                $this->assertSame($gone, $e->accessGone, "case {$i}");
            }
        }
    }

    /** Y4: a read TikTok answered with the account's token counts as an access check. */
    public function test_a_successful_read_marks_the_account_checked(): void
    {
        Http::fake([self::QUERY => Http::response(self::videos(['71' => [5, '#PekanGame']]))]);

        $this->platform()->readVideos($this->account, ['71']);

        $this->assertTrue($this->account->refresh()->access_checked_at->eq(now()));
    }

    /** Http::fake() appends stubs and the first match wins; start over with an empty set. */
    private function swapHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function startConnect(): string
    {
        $this->actingAsClipper($this->clipper);

        return $this->getConnectState();
    }

    private function getConnectState(string $nonce = self::NONCE): string
    {
        parse_str((string) parse_url($this->postJson('/api/clipper/accounts/tiktok/connect', ['nonce' => $nonce])->json('url'), PHP_URL_QUERY), $query);

        return $query['state'];
    }

    /** TikTok's redirect, then the signed-in tab's finish call, as the accounts page makes it. */
    private function finishConnect(string $state, string $nonce = self::NONCE): TestResponse
    {
        $location = (string) $this->get("/api/clipper/oauth/tiktok/callback?code=c1&state={$state}")->headers->get('Location');

        return $this->postJson('/api/clipper/accounts/tiktok/finish', ['code' => self::connectCode($location), 'nonce' => $nonce]);
    }

    private static function connectCode(string $location): string
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) ($query['tiktok'] ?? '');
    }
}
