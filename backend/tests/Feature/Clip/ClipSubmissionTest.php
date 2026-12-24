<?php

namespace Tests\Feature\Clip;

use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\ClipperPlatformAccount;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\ClipStatus;
use App\Services\Clip\ClipTermsService;
use App\Services\Clip\Platform\ClipPlatform;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clip\Platform\PlatformVideo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Lottery;
use RuntimeException;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 4: decision 30's automatic checks at submit, F5's error codes, the review
 * selection (first clips, then the sample), decision 28's frozen rate and C4's 30 days.
 */
class ClipSubmissionTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private CarbonImmutable $opened;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opened = CarbonImmutable::parse('2026-12-02 04:00:00');
        Carbon::setTestNow($this->opened);
        config(['clip.drivers.tiktok' => 'fake', 'clip.drivers.youtube' => 'fake']);
        Lottery::alwaysLose();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function form(int $campaignId, string $link, array $overrides = []): array
    {
        return ['campaign_id' => $campaignId, 'link' => $link, 'declared_disclosure' => true, 'declared_hashtag' => true, 'declared_own_public' => true, ...$overrides];
    }

    /** A clipper with a connected TikTok account and a public, tagged video posted an hour after opening. */
    private function ready(): array
    {
        $clipper = $this->clipper();
        $account = $this->connect($clipper);
        $id = $this->tiktokId($this->opened->addHour());
        FakeClipPlatform::publish($account, $id, 'Best play ever #pekangame #mlbb');
        $this->actingAsClipper($clipper);
        Carbon::setTestNow($this->opened->addHours(2));

        return [$clipper, $account, $id];
    }

    public function test_a_first_clip_enters_tracking_and_review_with_the_rate_frozen(): void
    {
        $campaign = $this->openCampaign();
        [$clipper, $account, $id] = $this->ready();

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))
            ->assertCreated()
            ->assertJsonPath('clip.status', 'in_review')
            ->assertJsonPath('clip.counting_day', 1)
            ->assertJsonPath('clip.video_url', "https://www.tiktok.com/@aina/video/{$id}");

        $clip = Clip::query()->sole();
        $this->assertSame(ClipStatus::Tracking, $clip->status);
        $this->assertSame(200, $clip->rate_per_1k_sen);
        $this->assertSame($account->id, $clip->clipper_platform_account_id);
        $this->assertTrue($clip->tracking_ends_at->equalTo($clip->submitted_at->addDays(30)));
        $this->assertSame(['first_clips'], $clip->openReview->reasons);
        $this->assertTrue($clip->posted_at->equalTo($this->opened->addHour()));

        // Decision 28: a later rate change does not touch a clip already tracking.
        $terms = $campaign->clipTerms;
        app(ClipTermsService::class)->save($campaign, [...$terms->only(['title', 'kol_name', 'brief', 'source_links', 'hashtags', 'platforms', 'min_views', 'max_per_clip_sen', 'budget_sen', 'is_open']), 'rate_per_1k_sen' => 500], AdminUser::factory()->superAdmin()->create());
        $this->assertSame(200, $clip->refresh()->rate_per_1k_sen);
    }

    public function test_after_the_first_clips_only_the_sample_goes_to_review(): void
    {
        PlatformSettings::current()->update(['clip_review_first_n' => 1]);
        $campaign = $this->openCampaign();
        [$clipper, $account] = $this->ready();

        $submit = function (bool $sampled) use ($campaign, $account) {
            $sampled ? Lottery::alwaysWin() : Lottery::alwaysLose();
            $id = $this->tiktokId($this->opened->addMinutes(random_int(1, 50)));
            FakeClipPlatform::publish($account, $id, '#PekanGame');

            return $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))->assertCreated();
        };

        $submit(false)->assertJsonPath('clip.status', 'in_review'); // the first clip, whatever the lottery says
        $submit(false)->assertJsonPath('clip.status', 'counting');
        $submit(true)->assertJsonPath('clip.status', 'in_review');
        $this->assertSame(['sample'], Clip::query()->latest('id')->first()->openReview->reasons);
    }

    public function test_a_zero_sample_never_reviews_after_the_first_clips(): void
    {
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0]);
        Lottery::alwaysWin();
        $campaign = $this->openCampaign();
        [, , $id] = $this->ready();

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))->assertCreated()->assertJsonPath('clip.status', 'counting');
    }

    public function test_every_automatic_check_refuses_with_its_own_code_and_writes_nothing(): void
    {
        $campaign = $this->openCampaign(['platforms' => ['tiktok']]);
        [$clipper, $account] = $this->ready();
        $other = $this->connect($this->clipper('Budi'));
        $refuse = fn (string $link, string $reason, ?int $campaignId = null) => $this->postJson('/api/clipper/clips', $this->form($campaignId ?? $campaign->id, $link))
            ->assertStatus(422)->assertJsonPath('reason', $reason);

        $refuse('https://example.com/video/1', 'not_a_link');
        $refuse('https://www.youtube.com/shorts/abcdefghijk', 'platform_not_allowed');

        $theirs = $this->tiktokId($this->opened->addHour());
        FakeClipPlatform::publish($other, $theirs, '#PekanGame');
        $refuse($this->tiktokLink($theirs), 'not_your_video');

        $private = $this->tiktokId($this->opened->addHour());
        FakeClipPlatform::publish($account, $private, '#PekanGame', isPublic: false);
        $refuse($this->tiktokLink($private), 'video_private');

        $early = $this->tiktokId($this->opened->subMinute());
        FakeClipPlatform::publish($account, $early, '#PekanGame');
        $refuse($this->tiktokLink($early), 'posted_before_open');

        $untagged = $this->tiktokId($this->opened->addHour());
        FakeClipPlatform::publish($account, $untagged, 'no tag #PekanGameFans');
        $refuse($this->tiktokLink($untagged), 'hashtag_missing');

        $closed = $this->openCampaign(['is_open' => false]);
        $refuse($this->tiktokLink($untagged), 'campaign_closed', $closed->id);

        $this->assertSame(0, Clip::query()->count());
    }

    public function test_the_platform_account_and_provider_must_exist(): void
    {
        $campaign = $this->openCampaign();
        [, , $id] = $this->ready();
        PlatformSettings::current()->update(['clip_youtube_open' => true]);

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, 'https://youtu.be/abcdefghijk'))
            ->assertStatus(422)->assertJsonPath('reason', 'no_connected_account');

        config(['clip.drivers.tiktok' => null]);
        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))
            ->assertStatus(422)->assertJsonPath('reason', 'platform_unavailable');
    }

    public function test_an_unreachable_platform_says_try_again(): void
    {
        $campaign = $this->openCampaign();
        [, , $id] = $this->ready();
        $this->app->instance(ClipPlatformRegistry::class, new class extends ClipPlatformRegistry
        {
            public function for(string $platform): ?ClipPlatform
            {
                return new class implements ClipPlatform
                {
                    public function findVideo(ClipperPlatformAccount $account, string $videoId): ?PlatformVideo
                    {
                        throw new ClipPlatformUnavailable('timeout');
                    }

                    public function readVideos(ClipperPlatformAccount $account, array $videoIds): array
                    {
                        throw new ClipPlatformUnavailable('timeout');
                    }
                };
            }
        });

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))
            ->assertStatus(422)->assertJsonPath('reason', 'platform_unreachable');
    }

    public function test_a_video_is_submitted_once_ever(): void
    {
        $campaign = $this->openCampaign();
        $second = $this->openCampaign();
        [, , $id] = $this->ready();

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))->assertCreated();
        $this->postJson('/api/clipper/clips', $this->form($second->id, $this->tiktokLink($id, 'other.name')))
            ->assertStatus(422)->assertJsonPath('reason', 'already_submitted');
    }

    public function test_all_three_ticks_are_required(): void
    {
        $campaign = $this->openCampaign();
        [, , $id] = $this->ready();

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id), ['declared_disclosure' => false]))
            ->assertStatus(422)->assertJsonValidationErrors('declared_disclosure');
        $this->assertSame(0, Clip::query()->count());
    }

    public function test_a_tiktok_share_link_is_resolved_from_its_redirect(): void
    {
        $campaign = $this->openCampaign();
        [, , $id] = $this->ready();
        Http::fake(['vt.tiktok.com/*' => Http::response('', 301, ['Location' => $this->tiktokLink($id).'?_r=1'])]);

        $this->postJson('/api/clipper/clips', $this->form($campaign->id, 'https://vt.tiktok.com/ZSabc123/'))->assertCreated();
    }

    public function test_a_clipper_lists_only_their_own_clips(): void
    {
        $campaign = $this->openCampaign();
        [, , $id] = $this->ready();
        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))->assertCreated();

        $this->getJson('/api/clipper/clips')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.campaign.title', 'Best plays');
        $this->actingAsClipper($this->clipper('Budi'));
        $this->getJson('/api/clipper/clips')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_clip_row_carries_its_campaign_cover(): void
    {
        $campaign = $this->openCampaign(['cover_image_url' => 'https://cdn.example.com/cover.jpg']);
        [, , $id] = $this->ready();
        $this->postJson('/api/clipper/clips', $this->form($campaign->id, $this->tiktokLink($id)))
            ->assertCreated()->assertJsonPath('clip.campaign.cover_image_url', 'https://cdn.example.com/cover.jpg');

        $this->getJson('/api/clipper/clips')->assertOk()->assertJsonPath('data.0.campaign.cover_image_url', 'https://cdn.example.com/cover.jpg');
    }

    public function test_a_platform_account_belongs_to_one_clipper_ever_and_three_per_platform(): void
    {
        $aina = $this->clipper();
        $this->connect($aina, 'tiktok', 'open-1');
        $this->connect($aina, 'tiktok', 'open-1'); // reconnecting the same account is fine
        $this->connect($aina, 'tiktok', 'open-2');
        $this->connect($aina, 'tiktok', 'open-3');

        $this->assertRefused('account_limit', fn () => $this->connect($aina, 'tiktok', 'open-4'));
        $this->assertRefused('account_taken', fn () => $this->connect($this->clipper('Budi'), 'tiktok', 'open-1'));
        $this->connect($aina, 'youtube', 'open-1'); // another platform's ID space
        $this->assertSame(4, ClipperPlatformAccount::query()->count());
    }

    public function test_the_fake_platform_is_refused_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);
        app(ClipPlatformRegistry::class)->for('tiktok');
    }

    private function assertRefused(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$reason}");
        } catch (ClipRefused $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
