<?php

namespace Tests\Feature\Clip;

use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipReviewService;
use App\Services\Clip\ClipTermsService;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformTokenStore;
use App\Services\Clip\Platform\YouTube\YouTubeClipPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 2026-12-23 addendum, build step 3 (Y2, Y3, Y10): YouTube behind the clip seams, and
 * the switch that keeps it to test clippers until its two reviews pass.
 */
class YouTubeClipPlatformTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private const NONCE = 'aina-tab-nonce-0001';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const REVOKE = 'https://oauth2.googleapis.com/revoke';

    private const CHANNELS = 'https://www.googleapis.com/youtube/v3/channels*';

    private const VIDEOS = 'https://www.googleapis.com/youtube/v3/videos*';

    private const SCOPE = 'https://www.googleapis.com/auth/youtube.readonly';

    private const LINK = 'https://www.youtube.com/shorts/abcdefghijk';

    private Clipper $clipper;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 04:00:00'));
        config([
            'clip.drivers' => ['tiktok' => null, 'youtube' => 'youtube'],
            'services.youtube' => ['client_id' => 'gid', 'client_secret' => 'gsecret', 'redirect_uri' => 'https://api.test/api/clipper/oauth/youtube/callback'],
            'services.clippers.url' => 'https://clippers.test',
        ]);
        Bus::fake([SendClipReviewEmailJob::class]);
        Http::preventStrayRequests();
        $this->clipper = $this->clipper();
        $this->clipper->forceFill(['is_test' => true])->save();
    }

    private function channel(string $id = 'UC-aina', ?Clipper $clipper = null, string $n = '1'): ClipperPlatformAccount
    {
        $account = $this->connect($clipper ?? $this->clipper, 'youtube', $id);
        $account->forceFill(['access_token' => "access-{$n}", 'access_expires_at' => now()->addHour(), 'refresh_token' => "refresh-{$n}", 'scopes' => self::SCOPE])->save();

        return $account;
    }

    /** @param  array<string, mixed>  $over */
    private static function video(string $id, int $views, array $over = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'snippet' => ['channelId' => 'UC-aina', 'title' => 'Clutch', 'description' => 'gg #PekanGame', 'publishedAt' => '2026-12-24T05:00:00Z'],
            'status' => ['privacyStatus' => 'public'],
            'contentDetails' => ['duration' => 'PT45S'],
            'paidProductPlacementDetails' => ['hasPaidProductPlacement' => true],
            'statistics' => ['viewCount' => (string) $views, 'likeCount' => '7', 'commentCount' => '2'],
        ], $over);
    }

    private static function error(int $status, string $reason): mixed
    {
        return Http::response(['error' => ['code' => $status, 'errors' => [['reason' => $reason]]]], $status);
    }

    private static function tokens(): array
    {
        return ['access_token' => 'access-new', 'expires_in' => 3599, 'refresh_token' => 'refresh-new', 'scope' => self::SCOPE, 'token_type' => 'Bearer'];
    }

    private static function mine(string $id = 'UC-aina'): array
    {
        return ['items' => [['id' => $id, 'snippet' => ['title' => 'Aina Shorts', 'thumbnails' => ['default' => ['url' => 'https://yt3.test/a.jpg']]]]]];
    }

    /** @return array<string, string> the Google authorize URL's query */
    private function start(): array
    {
        $this->actingAsClipper($this->clipper);
        $url = $this->postJson('/api/clipper/accounts/youtube/connect', ['nonce' => self::NONCE])->assertOk()->json('url');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function connectChannel(): TestResponse
    {
        $state = $this->start()['state'];
        $location = (string) $this->get("/api/clipper/oauth/youtube/callback?code=c1&state={$state}")->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $back);

        return $this->postJson('/api/clipper/accounts/youtube/finish', ['code' => $back['youtube'], 'nonce' => self::NONCE]);
    }

    private function platform(): YouTubeClipPlatform
    {
        return app(YouTubeClipPlatform::class);
    }

    public function test_a_channel_connects_with_the_one_scope_and_a_lasting_token(): void
    {
        Http::fake([self::TOKEN => Http::response(self::tokens()), self::CHANNELS => Http::response(self::mine())]);

        $this->connectChannel()->assertOk();

        $query = $this->start();
        $this->assertSame([self::SCOPE, 'offline', 'consent select_account', 'gid'], [$query['scope'], $query['access_type'], $query['prompt'], $query['client_id']]);
        $account = ClipperPlatformAccount::query()->sole();
        $this->assertSame(['youtube', 'UC-aina', 'Aina Shorts', 'https://yt3.test/a.jpg', 'access-new', 'refresh-new', null],
            [$account->platform, $account->external_id, $account->display_name, $account->avatar_url, $account->access_token, $account->refresh_token, $account->refresh_expires_at]);
    }

    public function test_a_google_account_with_no_channel_is_told_so(): void
    {
        Http::fake([self::TOKEN => Http::response(self::tokens()), self::REVOKE => Http::response(), self::CHANNELS => Http::sequence()->push(['items' => []])->push(['error' => ['code' => 401, 'errors' => [['reason' => 'youtubeSignupRequired']]]], 401)]);

        $this->connectChannel()->assertStatus(422)->assertJsonPath('reason', 'no_channel');
        $this->connectChannel()->assertStatus(422)->assertJsonPath('reason', 'no_channel');
        $this->assertSame(0, ClipperPlatformAccount::query()->count());
    }

    /** Google's revoke ends every grant of that Google login to our project, so a refused fourth channel must not end the three. */
    public function test_a_refused_connect_never_revokes_channels_already_connected(): void
    {
        foreach (['UC-1', 'UC-2', 'UC-3'] as $id) {
            $this->channel($id);
        }
        Http::fake([self::TOKEN => Http::response(self::tokens()), self::CHANNELS => Http::response(self::mine('UC-4')), self::REVOKE => Http::response()]);

        $this->connectChannel()->assertStatus(422)->assertJsonPath('reason', 'account_limit');

        Http::assertNotSent(fn (Request $r) => $r->url() === self::REVOKE);
    }

    public function test_a_channel_of_another_clipper_is_refused_and_keeps_its_grant(): void
    {
        $this->channel('UC-aina', $this->clipper('Budi'));
        Http::fake([self::TOKEN => Http::response(self::tokens()), self::CHANNELS => Http::response(self::mine()), self::REVOKE => Http::response()]);

        $this->connectChannel()->assertStatus(422)->assertJsonPath('reason', 'account_taken');

        Http::assertNotSent(fn (Request $r) => $r->url() === self::REVOKE);
    }

    /** The access token lasts an hour, so the refresh token is what a disconnect revokes; only with the last channel. */
    public function test_disconnect_revokes_the_refresh_token_only_with_the_last_channel(): void
    {
        [$first, $second] = [$this->channel('UC-1', n: '1'), $this->channel('UC-2', n: '2')];
        Http::fake([self::REVOKE => Http::response()]);

        app(ClipperPlatformAccountService::class)->disconnect($first);
        Http::assertNothingSent();
        $this->assertNull($first->refresh()->refresh_token);

        app(ClipperPlatformAccountService::class)->disconnect($second);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === self::REVOKE && $r['token'] === 'refresh-2');
    }

    public function test_it_reads_public_videos_of_the_channel_in_batches_of_fifty(): void
    {
        $account = $this->channel();
        Http::fake([self::VIDEOS => fn (Request $r) => Http::response(['items' => array_map(fn ($id) => self::video($id, 1200), explode(',', $r['id']))])]);

        $stats = $this->platform()->readVideos($account, array_map(fn ($i) => "video{$i}", range(1, 60)));

        $this->assertCount(60, $stats);
        $this->assertSame([1200, "Clutch\ngg #PekanGame", 7, 2], [$stats['video1']->views, $stats['video1']->caption, $stats['video1']->likes, $stats['video1']->comments]);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer access-1') && $r['part'] === 'snippet,statistics,status,contentDetails,paidProductPlacementDetails');
        $this->assertNotNull($account->refresh()->access_checked_at);
    }

    /** The owner's token can read their own private videos: those, and other channels' videos, are "not returned". */
    public function test_a_video_made_private_or_of_another_channel_is_not_counted(): void
    {
        $account = $this->channel();
        Http::fake([self::VIDEOS => Http::response(['items' => [
            self::video('private', 9, ['status' => ['privacyStatus' => 'private']]),
            self::video('unlisted', 9, ['status' => ['privacyStatus' => 'unlisted']]),
            self::video('other', 9, ['snippet' => ['channelId' => 'UC-other']]),
            self::video('hidden', 9, ['statistics' => ['likeCount' => null]]),
        ]])]);

        $stats = $this->platform()->readVideos($account, ['private', 'unlisted', 'other', 'hidden']);

        $this->assertSame(['hidden'], array_keys($stats));
        $this->assertNull($stats['hidden']->likes);
        $this->assertFalse($this->platform()->findVideo($account, 'private')->isPublic);
        $this->assertNull($this->platform()->findVideo($account, 'other'));
    }

    /** M2: our quota, a disabled API or a broken answer never reads as "no videos" and never blames the clipper. */
    public function test_a_quota_or_project_problem_changes_nothing(): void
    {
        $account = $this->channel();
        Http::fake([self::VIDEOS => Http::sequence()
            ->push(['error' => ['code' => 403, 'errors' => [['reason' => 'quotaExceeded']]]], 403)
            ->push(['error' => ['code' => 403, 'errors' => [['reason' => 'accessNotConfigured']]]], 403)
            ->push(['kind' => 'x'])
            ->push([], 500)]);

        foreach (range(1, 4) as $_) {
            try {
                $this->platform()->readVideos($account, ['a']);
                $this->fail('Expected the check to be skipped.');
            } catch (ClipPlatformUnavailable) {
            }
        }
        $this->assertNull($account->refresh()->reauth_required_at);
        Http::assertSentCount(4);
    }

    public function test_a_rejected_token_is_refreshed_once_and_the_refresh_token_kept(): void
    {
        $account = $this->channel();
        Http::fake([
            self::VIDEOS => Http::sequence()->push(['error' => ['code' => 401, 'errors' => [['reason' => 'authError']]]], 401)->push(['items' => [self::video('a', 5)]]),
            self::TOKEN => Http::response(['access_token' => 'access-2', 'expires_in' => 3599, 'scope' => self::SCOPE]),
        ]);

        $this->assertSame(5, $this->platform()->readVideos($account, ['a'])['a']->views);
        $this->assertSame(['access-2', 'refresh-1'], [$account->refresh()->access_token, $account->refresh_token]);
    }

    public function test_only_a_plain_invalid_grant_means_the_access_is_gone(): void
    {
        $account = $this->channel();
        Http::fake([self::TOKEN => Http::sequence()
            ->push(['error' => 'invalid_grant'], 400)
            ->push(['error' => 'invalid_grant', 'error_subtype' => 'invalid_rapt'], 400)
            ->push(['error' => 'invalid_client'], 401)]);

        $this->assertSame(['gone', 'failed', 'failed'], array_map(fn () => app(PlatformTokenStore::class)->check($account), range(1, 3)));
    }

    /** Y5: at most 3 minutes; a live stream reads as P0D and is not a Short either. */
    public function test_a_video_over_three_minutes_or_with_no_length_is_refused_at_submit(): void
    {
        $campaign = $this->openCampaign();
        $this->channel();
        $durations = ['PT3M1S', 'PT1H', 'P1DT5S', 'P0D', null];
        Http::fake([self::VIDEOS => Http::sequence(array_map(fn ($d) => Http::response(['items' => [self::video('abcdefghijk', 5, ['contentDetails' => ['duration' => $d]])]]), [...$durations, 'PT3M']))]);

        foreach ($durations as $_) {
            $this->submitShort($campaign->id)->assertStatus(422)->assertJsonPath('reason', 'video_too_long');
        }
        $this->submitShort($campaign->id)->assertSuccessful();
    }

    /** Y7: YouTube says the paid promotion box is off: accepted, but a person looks, once. */
    public function test_a_video_without_the_paid_promotion_box_goes_to_review_once(): void
    {
        $this->noRoutineReviews();
        $campaign = $this->openCampaign();
        $this->channel();
        $off = ['paidProductPlacementDetails' => ['hasPaidProductPlacement' => false]];
        Http::fake([self::VIDEOS => Http::response(['items' => [self::video('abcdefghijk', 5, $off)]])]);

        $this->submitShort($campaign->id)->assertSuccessful()->assertJsonPath('clip.review_note', 'disclosure');
        $clip = Clip::query()->sole();
        $this->assertSame(['disclosure'], $clip->openReview->reasons);
        $this->getJson('/api/clipper/clips')->assertJsonPath('data.0.review_note', 'disclosure')->assertJsonPath('platforms', ['youtube']);

        app(ClipReviewService::class)->decide($clip, AdminUser::factory()->superAdmin()->create(), true, null, true, null);
        $this->check(1);
        $this->assertNull($clip->refresh()->open_review_id);
        $this->assertSame(5, $clip->counted_views);
        $this->getJson('/api/clipper/clips')->assertJsonPath('data.0.review_note', null);
    }

    /** Y24: the clipper is told what they can fix; the checks they could learn to avoid stay unnamed. */
    public function test_a_clipper_sees_only_the_review_reasons_they_may_know(): void
    {
        $campaign = $this->openCampaign();
        $this->channel();
        Http::fake([self::VIDEOS => Http::response(['items' => [self::video('abcdefghijk', 5, ['paidProductPlacementDetails' => ['hasPaidProductPlacement' => false]])]])]);

        // One of the first clips AND the box is off: the one to act on wins.
        $this->submitShort($campaign->id)->assertSuccessful()->assertJsonPath('clip.review_note', 'disclosure');

        $review = Clip::query()->sole()->openReview;
        foreach ([['first_clips'], ['first_clips', 'spike']] as $reasons) {
            $review->forceFill(['reasons' => $reasons])->save();
            $this->getJson('/api/clipper/clips')->assertJsonPath('data.0.review_note', 'first_clips');
        }
        foreach (['sample', 'earnings', 'spike', 'drop', 'missing', 'spot_check'] as $reason) {
            $review->forceFill(['reasons' => [$reason]])->save();
            $this->getJson('/api/clipper/clips')->assertJsonPath('data.0.status', 'in_review')->assertJsonPath('data.0.review_note', null);
        }
    }

    public function test_a_box_turned_off_after_submit_is_caught_at_the_next_check(): void
    {
        $this->noRoutineReviews();
        $campaign = $this->openCampaign();
        $this->channel();
        $box = true;
        Http::fake([self::VIDEOS => function () use (&$box) {
            return Http::response(['items' => [self::video('abcdefghijk', 5, ['paidProductPlacementDetails' => $box === null ? ['hasPaidProductPlacement' => null] : ['hasPaidProductPlacement' => $box]])]]);
        }]);

        $this->submitShort($campaign->id)->assertSuccessful();
        $clip = Clip::query()->sole();
        $box = null; // not said is not "off"
        $this->check(1);
        $this->assertNull($clip->refresh()->open_review_id);

        $box = false;
        $this->check(2);
        $this->assertSame(['disclosure'], $clip->refresh()->openReview->reasons);
    }

    private function noRoutineReviews(): void
    {
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0]);
    }

    /** The n-th 12-hour check, with a token still valid then. */
    private function check(int $n): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-24 04:00:00')->addHours(13 * $n));
        ClipperPlatformAccount::query()->update(['access_expires_at' => now()->addHour()]);
        $this->assertSame(1, app(ClipTrackingService::class)->run()['checked']);
    }

    private function submitShort(int $campaignId): TestResponse
    {
        $this->actingAsClipper($this->clipper);

        return $this->postJson('/api/clipper/clips', ['campaign_id' => $campaignId, 'link' => self::LINK, 'declared_disclosure' => true, 'declared_hashtag' => true, 'declared_own_public' => true]);
    }

    public function test_only_test_clippers_reach_youtube_until_the_switch_is_on(): void
    {
        $campaign = $this->openCampaign();
        $aina = $this->clipper('Budi');
        $this->channel('UC-aina', $aina);
        $this->actingAsClipper($aina);
        $submit = fn () => $this->postJson('/api/clipper/clips', ['campaign_id' => $campaign->id, 'link' => self::LINK, 'declared_disclosure' => true, 'declared_hashtag' => true, 'declared_own_public' => true]);

        $this->getJson('/api/clipper/accounts')->assertJsonPath('platforms', []);
        $this->postJson('/api/clipper/accounts/youtube/connect', ['nonce' => self::NONCE])->assertStatus(422)->assertJsonPath('reason', 'platform_unavailable');
        $submit()->assertStatus(422)->assertJsonPath('reason', 'platform_unavailable');
        $this->assertSame(['tiktok'], app(ClipTermsService::class)->formDefaults()['platforms']);

        PlatformSettings::current()->update(['clip_youtube_open' => true]);
        Http::fake([self::VIDEOS => Http::response(['items' => [self::video('abcdefghijk', 5)]])]);

        $this->getJson('/api/clipper/accounts')->assertJsonPath('platforms', ['youtube']);
        $this->postJson('/api/clipper/accounts/youtube/connect', ['nonce' => self::NONCE])->assertOk();
        $submit()->assertSuccessful();
        $this->assertSame('youtube', Clip::query()->sole()->platform);
        $this->assertSame(['youtube'], app(ClipTermsService::class)->formDefaults()['platforms']);
    }

    public function test_a_super_admin_marks_a_test_clipper_and_opens_youtube(): void
    {
        $budi = $this->clipper('Budi');
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $this->postJson("/api/pekanclip/clippers/{$budi->id}/test", ['is_test' => true])->assertForbidden();

        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $this->postJson("/api/pekanclip/clippers/{$budi->id}/test", [])->assertUnprocessable();
        $this->postJson("/api/pekanclip/clippers/{$budi->id}/test", ['is_test' => true])->assertOk()->assertJsonPath('is_test', true);
        $this->getJson('/api/pekanclip/clippers')->assertJsonPath('data.0.is_test', true);

        $this->getJson('/api/pekanclip/settings')->assertJsonPath('clip_youtube_open', false);
        $this->patchJson('/api/pekanclip/settings', ['clip_youtube_open' => true])->assertOk()->assertJsonPath('clip_youtube_open', true);
    }
}
