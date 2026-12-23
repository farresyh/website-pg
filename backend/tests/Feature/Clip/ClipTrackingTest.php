<?php

namespace Tests\Feature\Clip;

use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\ClipSnapshot;
use App\Models\LedgerEntry;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\ClipReviewService;
use App\Services\Clip\ClipStatus;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipTermsService;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\ClipPlatform;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clip\Platform\PlatformVideo;
use App\Services\Clipper\ClipperAccountService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Lottery;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 5: the 12-hour check and clip money. Credits are a target (S9) capped by the
 * budget left; a lower count never takes money back (decision 33); a spike over the hold
 * threshold waits for an admin (C5); gone twice in a row makes a clip unavailable and reverses
 * it (decision 34), restorable within the budget (S12); reject reverses (decision 37);
 * nothing is checked after day 30 (C4). Rate RM2 per 1,000 views throughout: 1,000 views = 200 sen.
 */
class ClipTrackingTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private CarbonImmutable $start;

    private Campaign $campaign;

    private Clipper $clipper;

    private ClipperPlatformAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->start = CarbonImmutable::parse('2026-12-02 04:00:00');
        Carbon::setTestNow($this->start);
        config(['clip.drivers.tiktok' => 'fake']);
        Bus::fake([SendClipReviewEmailJob::class]);
        Lottery::alwaysLose();
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0]);
        $this->campaign = $this->openCampaign();
        $this->clipper = $this->clipper();
        $this->account = $this->connect($this->clipper);
        Carbon::setTestNow($this->start->addHour()); // clips are posted after the campaign opened
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    /** A clip submitted now, its video at `$views`. */
    private function clip(int $views = 0, ?Campaign $campaign = null): Clip
    {
        $id = $this->tiktokId(CarbonImmutable::now()->subMinutes(5));
        FakeClipPlatform::publish($this->account, $id, 'Savage #PekanGame', views: $views);

        return app(ClipSubmissionService::class)->submit($this->clipper, $campaign ?? $this->campaign, $this->tiktokLink($id), true);
    }

    private function views(Clip $clip, int $views): void
    {
        FakeClipPlatform::update('tiktok', $clip->video_id, ['views' => $views]);
    }

    /** Advance to the next 12-hour check and run the tracker. */
    private function check(int $hours = 12): array
    {
        Carbon::setTestNow(CarbonImmutable::now()->addHours($hours));

        return app(ClipTrackingService::class)->run();
    }

    private function earned(Clip $clip): int
    {
        return app(ClipCreditService::class)->netCreditedSen($clip->id);
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::Clipper, $this->clipper->id);
    }

    private function used(): int
    {
        return app(ClipTermsService::class)->usedSen($this->campaign->clipTerms()->firstOrFail());
    }

    private function admin(): AdminUser
    {
        return AdminUser::factory()->superAdmin()->create();
    }

    public function test_credits_follow_the_highest_count_and_a_drop_never_takes_money_back(): void
    {
        $clip = $this->clip();

        $this->views($clip, 1_000);
        $this->check(); // the first check is 12 hours after submit: the submit itself queried TikTok
        $this->assertSame(200, $this->earned($clip));

        $this->check(1); // not 12 hours yet: nothing new
        $this->assertSame(1, ClipSnapshot::query()->count());

        $this->views($clip, 2_500);
        $this->check();
        $this->assertSame(500, $this->earned($clip));

        $this->views($clip, 2_000); // a 20% drop: flagged, never clawed back
        $this->check();
        $this->assertSame(500, $this->earned($clip));
        $this->assertSame(2_500, $clip->refresh()->counted_views);
        $this->assertContains('drop', $clip->openReview->reasons);

        $this->views($clip, 3_001);
        $this->check();
        $this->assertSame(600, $this->earned($clip)); // floor(3,001 × 200 ÷ 1000)
        $this->assertSame(600, $this->balance());
        $this->assertSame(3, LedgerEntry::query()->where('type', ClipCreditService::CREDIT)->count());
    }

    public function test_the_budget_caps_credits_and_a_raise_lets_a_clip_catch_up(): void
    {
        $terms = $this->campaign->clipTerms;
        app(ClipTermsService::class)->save($this->campaign, [...$terms->only(['title', 'kol_name', 'brief', 'source_links', 'hashtags', 'platforms', 'min_views', 'max_per_clip_sen', 'rate_per_1k_sen', 'is_open']), 'budget_sen' => 1_000], $this->admin());
        $a = $this->clip(4_000);
        $b = $this->clip(2_000);

        $this->check();
        $this->assertSame(800, $this->earned($a));
        $this->assertSame(200, $this->earned($b)); // RM2 left of the RM10 budget
        $this->assertSame(1_000, $this->used());
        $this->assertFalse(app(ClipTermsService::class)->acceptingClips($terms->refresh(), $this->campaign->refresh()));

        app(ClipTermsService::class)->save($this->campaign, [...$terms->only(['title', 'kol_name', 'brief', 'source_links', 'hashtags', 'platforms', 'min_views', 'max_per_clip_sen', 'rate_per_1k_sen', 'is_open']), 'budget_sen' => 1_500], $this->admin());
        $this->check();
        $this->assertSame(400, $this->earned($b)); // S9: a target, so it catches up
        $this->assertSame(1_200, $this->used());
    }

    public function test_a_spike_holds_the_clip_until_an_admin_clears_it(): void
    {
        $clip = $this->clip();
        $this->views($clip, 15_000); // 3,000 sen in one check, over the RM20 hold

        $this->check();
        $clip->refresh();
        $this->assertNotNull($clip->held_at);
        $this->assertSame(0, $this->earned($clip));
        $this->assertSame(['spike'], $clip->openReview->reasons);

        Sanctum::actingAs($this->clipper->login()->firstOrFail(), ['*'], 'affiliate');
        $this->getJson('/api/clipper/clips')->assertJsonPath('data.0.status', 'held')->assertJsonPath('data.0.counted_views', 15_000);

        app(ClipReviewService::class)->decide($clip, $this->admin(), true, null, true, null);
        $clip->refresh();
        $this->assertNull($clip->held_at);
        $this->assertSame(3_000, $this->earned($clip)); // credited at once on approval

        $this->views($clip, 16_000);
        $this->check();
        $this->assertSame(3_200, $this->earned($clip));
    }

    public function test_reject_reverses_everything_even_after_a_payout_leaving_a_debt(): void
    {
        $clip = $this->clip(6_000);
        $this->check(); // 1,200 sen: past RM10, so it is in the queue
        $this->assertSame(1_200, $this->balance());
        app(LedgerService::class)->withdraw(LedgerOwnerType::Clipper, $this->clipper->id, 1_200);

        app(ClipReviewService::class)->decide($clip, $this->admin(), false, 'Bought views', false, null);

        $this->assertSame(ClipStatus::Rejected, $clip->refresh()->status);
        $this->assertSame(0, $this->earned($clip));
        $this->assertSame(-1_200, $this->balance()); // decision 37: taken from future earnings
        $this->assertSame(0, $this->used()); // the budget comes back

        $this->views($clip, 9_000);
        $this->check();
        $this->assertSame(0, $this->earned($clip));
    }

    public function test_dropping_one_of_several_required_hashtags_counts_as_missing(): void
    {
        // G5: a campaign may require several tags; each must stay in the caption.
        $campaign = $this->openCampaign(['hashtags' => ['#PekanGame', '#MLBB']]);
        Carbon::setTestNow(CarbonImmutable::now()->addHour());
        $id = $this->tiktokId(CarbonImmutable::now()->subMinutes(5));
        FakeClipPlatform::publish($this->account, $id, 'Savage #PekanGame', views: 1_000);
        $this->expectExceptionObject(new ClipRefused('hashtag_missing', "Put #MLBB in the video's caption."));
        app(ClipSubmissionService::class)->submit($this->clipper, $campaign, $this->tiktokLink($id), true);
    }

    public function test_a_check_flags_a_clip_that_lost_one_of_its_hashtags(): void
    {
        $campaign = $this->openCampaign(['hashtags' => ['#PekanGame', '#MLBB']]);
        Carbon::setTestNow(CarbonImmutable::now()->addHour());
        $id = $this->tiktokId(CarbonImmutable::now()->subMinutes(5));
        FakeClipPlatform::publish($this->account, $id, 'Savage #PekanGame #MLBB', views: 1_000);
        $clip = app(ClipSubmissionService::class)->submit($this->clipper, $campaign, $this->tiktokLink($id), true);
        $this->check();
        $this->assertSame(200, $this->earned($clip));

        FakeClipPlatform::update('tiktok', $id, ['caption' => 'Savage #PekanGame']);
        $this->check();

        $this->assertSame(1, $clip->refresh()->missing_checks);
        $this->assertSame(['missing'], $clip->openReview->reasons);
    }

    public function test_gone_twice_in_a_row_makes_a_clip_unavailable_and_restore_credits_it_again(): void
    {
        $clip = $this->clip(2_000);
        $this->check();
        $this->assertSame(400, $this->earned($clip));

        FakeClipPlatform::update('tiktok', $clip->video_id, ['caption' => 'tag removed']);
        $this->check();
        $this->assertSame(1, $clip->refresh()->missing_checks);
        $this->assertSame(['missing'], $clip->openReview->reasons);
        $this->assertSame(400, $this->earned($clip));

        FakeClipPlatform::delete('tiktok', $clip->video_id);
        $this->check();
        $clip->refresh();
        $this->assertSame(ClipStatus::Unavailable, $clip->status);
        $this->assertSame(0, $this->earned($clip));

        app(ClipCreditService::class)->restore($clip->id, $this->admin());
        $this->assertSame(ClipStatus::Tracking, $clip->refresh()->status);
        $this->assertSame(400, $this->earned($clip));
    }

    public function test_restore_is_refused_when_the_budget_left_is_short(): void
    {
        $clip = $this->clip(2_000);
        $this->check();
        FakeClipPlatform::delete('tiktok', $clip->video_id);
        $this->check();
        $this->check();
        $this->assertSame(ClipStatus::Unavailable, $clip->refresh()->status);

        $other = $this->clip(99_000); // takes 19,800 of the 20,000 budget once cleared
        PlatformSettings::current()->update(['clip_spike_hold_sen' => 1_000_000]);
        $this->check();
        $this->assertSame(19_800, $this->earned($other));

        try {
            app(ClipCreditService::class)->restore($clip->id, $this->admin());
            $this->fail('expected budget_short');
        } catch (ClipRefused $e) {
            $this->assertSame('budget_short', $e->reason);
            $this->assertStringContainsString('RM2.00', $e->getMessage());
        }
        $this->assertSame(ClipStatus::Unavailable, $clip->refresh()->status);
    }

    public function test_past_the_earnings_threshold_a_clip_is_reviewed_once(): void
    {
        $clip = $this->clip(4_000);
        $this->check(); // 800 sen, under RM10
        $this->assertNull($clip->refresh()->open_review_id);

        $this->views($clip, 6_000);
        $this->check(); // 1,200 sen
        $this->assertSame(['earnings'], $clip->refresh()->openReview->reasons);
        app(ClipReviewService::class)->decide($clip, $this->admin(), true, null, true, null);

        $this->views($clip, 9_000);
        $this->check();
        $this->assertNull($clip->refresh()->open_review_id);
        $this->assertSame(1_800, $this->earned($clip));
    }

    public function test_a_spot_check_puts_a_live_clip_in_the_queue_so_it_can_be_rejected(): void
    {
        $clip = $this->clip(3_000);
        $this->check();
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/pekanclip/clips/{$clip->id}/send-to-review")->assertOk();
        $this->assertSame(['spot_check'], $clip->refresh()->openReview->reasons);
        app(ClipReviewService::class)->decide($clip, $this->admin(), false, 'Bought views', false, null);
        $this->assertSame(0, $this->earned($clip));

        $this->postJson("/api/pekanclip/clips/{$clip->id}/send-to-review")->assertStatus(422)->assertJsonPath('reason', 'not_reviewable');
    }

    public function test_a_budget_capped_clip_is_not_held_as_a_spike(): void
    {
        $terms = $this->campaign->clipTerms;
        app(ClipTermsService::class)->save($this->campaign, [...$terms->only(['title', 'kol_name', 'brief', 'source_links', 'hashtags', 'platforms', 'min_views', 'max_per_clip_sen', 'rate_per_1k_sen', 'is_open']), 'budget_sen' => 1_000], $this->admin());
        $clip = $this->clip(5_000);
        $this->check(); // 1,000 sen, the whole budget
        foreach ([9_000, 13_000, 16_000] as $views) { // owed grows past RM20; each check adds at most RM8
            $this->views($clip, $views);
            $this->check();
        }

        $clip->refresh();
        $this->assertNull($clip->held_at);
        $this->assertNotContains('spike', $clip->openReview?->reasons ?? []);
        $this->assertSame(1_000, $this->earned($clip));
    }

    /**
     * TikTok's grant (2026-12-06): "no more frequently than once every 12 hours". The submit's
     * own ownership query counts as a check, so the hourly run never queries a clip again
     * within 12 hours of it, nor in a final hour before day 30.
     */
    public function test_a_clip_is_never_queried_twice_within_twelve_hours(): void
    {
        $clip = $this->clip(1_000);
        $this->assertEquals($clip->submitted_at, $clip->last_checked_at);

        for ($hour = 1; $hour < 12; $hour++) {
            $this->check(1);
        }
        $this->assertSame(0, ClipSnapshot::query()->count());

        $this->check(1); // hour 12
        $this->assertSame(1, ClipSnapshot::query()->count());

        // Checked 11 hours before the end: the final hour does not bring a check forward.
        Carbon::setTestNow($clip->tracking_ends_at->subHours(11));
        app(ClipTrackingService::class)->run();
        $this->views($clip, 4_000);
        Carbon::setTestNow($clip->tracking_ends_at->subMinutes(30));
        app(ClipTrackingService::class)->run();

        $checks = ClipSnapshot::query()->orderBy('id')->pluck('checked_at');
        foreach ($checks->slice(1)->values() as $i => $at) {
            $this->assertGreaterThanOrEqual(12 * 3600, $checks[$i]->diffInSeconds($at, true));
        }
        $this->assertSame(1_000, $clip->refresh()->counted_views);
    }

    /** C6 (granted 2026-12-06): a spike with a healthy like rate is credited, no hold. */
    public function test_a_spike_with_a_like_rate_at_the_pass_line_is_credited_without_a_hold(): void
    {
        $clip = $this->clip();
        $this->views($clip, 15_000);
        FakeClipPlatform::update('tiktok', $clip->video_id, ['likes' => 450, 'comments' => 12]); // 3.0%

        $this->check();

        $clip->refresh();
        $this->assertNull($clip->held_at);
        $this->assertSame(3_000, $this->earned($clip));
        $this->assertSame(['earnings'], $clip->openReview->reasons); // past RM10, reviewed as any clip is; not a spike
    }

    /** C6: below the line the spike is held for a person, who sees the counts; never a reject. */
    public function test_a_spike_with_a_low_like_rate_is_held_and_the_reviewer_sees_the_counts(): void
    {
        $clip = $this->clip();
        $this->views($clip, 15_000);
        FakeClipPlatform::update('tiktok', $clip->video_id, ['likes' => 449, 'comments' => 3]);

        $this->check();

        $clip->refresh();
        $this->assertNotNull($clip->held_at);
        $this->assertSame(0, $this->earned($clip));
        $this->assertSame(['spike'], $clip->openReview->reasons);
        $this->assertSame(ClipStatus::Tracking, $clip->status); // a signal, never a rejection

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $this->getJson('/api/clips/review-queue')
            ->assertJsonPath('data.0.latest_check.views', 15_000)
            ->assertJsonPath('data.0.latest_check.likes', 449)
            ->assertJsonPath('data.0.latest_check.comments', 3);

        // The clipper never sees them (the grant: review staff only).
        Sanctum::actingAs($this->clipper->login()->firstOrFail(), ['*'], 'affiliate');
        $this->assertStringNotContainsString('likes', $this->getJson('/api/clipper/clips')->getContent());
    }

    /** C5 stands when a platform gives no like count. */
    public function test_a_spike_without_a_like_count_is_held(): void
    {
        $clip = $this->clip();
        $this->views($clip, 15_000);
        FakeClipPlatform::update('tiktok', $clip->video_id, ['likes' => null, 'comments' => null]);

        $this->check();

        $this->assertNotNull($clip->refresh()->held_at);
        $this->assertNull(ClipSnapshot::query()->value('likes'));
    }

    public function test_a_suspended_clippers_clips_pause(): void
    {
        $clip = $this->clip(1_000);
        $this->check();
        app(ClipperAccountService::class)->suspend($this->clipper, 'Fraud check');
        $this->views($clip, 5_000);

        $this->check();

        $this->assertSame(1_000, $clip->refresh()->counted_views);
        $this->assertSame(200, $this->earned($clip));
    }

    public function test_only_a_super_admin_clears_a_hold(): void
    {
        $clip = $this->clip(15_000);
        $this->check();
        $this->assertNotNull($clip->refresh()->held_at);

        try {
            app(ClipReviewService::class)->decide($clip, AdminUser::factory()->create(['role' => 'admin']), true, null, true, null);
            $this->fail('expected super_admin_only');
        } catch (ClipRefused $e) {
            $this->assertSame('super_admin_only', $e->reason);
        }
        $this->assertNotNull($clip->refresh()->held_at);
        $this->assertSame(0, $this->earned($clip));

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $this->getJson('/api/clips/review-queue')->assertJsonPath('data.0.status', 'held')->assertJsonPath('data.0.counted_views', 15_000);
    }

    public function test_nothing_is_checked_after_thirty_days(): void
    {
        $clip = $this->clip(1_000);
        $this->check();
        Carbon::setTestNow($clip->tracking_ends_at->subMinute());
        $this->views($clip, 50_000);

        $this->check(1);

        $clip->refresh();
        $this->assertSame(ClipStatus::Final, $clip->status);
        $this->assertSame(1_000, $clip->counted_views);
        $this->assertSame(1, ClipSnapshot::query()->count());
    }

    public function test_an_unreachable_platform_changes_nothing(): void
    {
        $clip = $this->clip(1_000);
        $this->app->instance(ClipPlatformRegistry::class, new class extends ClipPlatformRegistry
        {
            public function for(string $platform): ?ClipPlatform
            {
                return new class implements ClipPlatform
                {
                    public function findVideo(ClipperPlatformAccount $account, string $videoId): ?PlatformVideo
                    {
                        return null;
                    }

                    public function readVideos(ClipperPlatformAccount $account, array $videoIds): array
                    {
                        throw new ClipPlatformUnavailable('down');
                    }
                };
            }
        });

        $this->assertSame(1, $this->check()['skipped_accounts']);
        $this->assertSame(0, ClipSnapshot::query()->count());
        $this->assertEquals($clip->submitted_at, $clip->refresh()->last_checked_at); // the submit's query
    }

    public function test_checks_older_than_thirty_days_are_pruned_and_the_count_stays(): void
    {
        $clip = $this->clip(1_000);
        $this->check();
        Carbon::setTestNow(CarbonImmutable::now()->addDays(31));

        $this->assertSame(1, app(ClipTrackingService::class)->pruneSnapshots());
        $this->assertSame(1_000, $clip->refresh()->counted_views);
    }

    /** 2026-12-24 addendum M1: nothing below the campaign's minimum views; at it, paid from the first view. */
    public function test_a_clip_earns_nothing_below_the_minimum_then_everything_from_the_first_view(): void
    {
        $clip = $this->limitedClip(minViews: 5_000, maxPerClipSen: 10_000, views: 4_999);
        $this->check();
        $this->assertSame([0, 0], [$this->earned($clip), $this->used()]);
        $this->assertSame(0, LedgerEntry::query()->where('type', ClipCreditService::CREDIT)->count());

        $this->views($clip, 5_000);
        $this->check();
        $this->assertSame(500, $this->earned($clip)); // 5,000 views at RM1, not one view's worth

        $this->views($clip, 4_000); // a drop back under the minimum takes nothing back
        $this->check();
        $this->assertSame(500, $this->earned($clip));
    }

    /** M2: a clip stops at its cap, and the views past it are not a spike. */
    public function test_a_clip_stops_at_its_cap_and_is_not_held_past_it(): void
    {
        PlatformSettings::current()->update(['clip_spike_hold_sen' => 100_000]);
        $clip = $this->limitedClip(minViews: 5_000, maxPerClipSen: 10_000, views: 99_000);
        $this->check();
        $this->assertSame(9_900, $this->earned($clip));

        PlatformSettings::current()->update(['clip_spike_hold_sen' => 2_000]);
        $this->views($clip, 400_000); // worth RM1 more, not RM301
        $this->check();
        $this->assertSame(10_000, $this->earned($clip));
        $this->assertNull($clip->refresh()->held_at);
    }

    /** M3: with a high minimum the views below it earn nothing, so the crossing check is the one a person must see. */
    public function test_crossing_a_high_minimum_is_held_as_a_spike(): void
    {
        $clip = $this->limitedClip(minViews: 50_000, maxPerClipSen: 0, views: 49_999);
        $this->check();
        $this->views($clip, 50_001);
        $this->check();
        $this->assertNotNull($clip->refresh()->held_at);
        $this->assertSame(0, $this->earned($clip));
    }

    /** M4: the limits are frozen at submit, like the rate; the campaign's budget still wins over the cap. */
    public function test_a_clip_keeps_the_limits_it_was_submitted_under(): void
    {
        $clip = $this->limitedClip(minViews: 5_000, maxPerClipSen: 1_000, views: 9_000);
        $this->setTerms(['min_views' => 20_000, 'max_per_clip_sen' => 0, 'budget_sen' => 800]);
        $this->check();
        $this->assertSame(800, $this->earned($clip));

        $this->setTerms(['budget_sen' => 50_000]);
        $this->views($clip, 90_000);
        $this->check();
        $this->assertSame(1_000, $this->earned($clip));
    }

    private function limitedClip(int $minViews, int $maxPerClipSen, int $views): Clip
    {
        $this->setTerms(['rate_per_1k_sen' => 100, 'min_views' => $minViews, 'max_per_clip_sen' => $maxPerClipSen]);

        return $this->clip($views);
    }

    /** @param  array<string, mixed>  $changes */
    private function setTerms(array $changes): void
    {
        $terms = $this->campaign->clipTerms()->firstOrFail();
        app(ClipTermsService::class)->save($this->campaign, [...$terms->only(['title', 'kol_name', 'brief', 'source_links', 'hashtags', 'platforms', 'budget_sen', 'rate_per_1k_sen', 'min_views', 'max_per_clip_sen', 'is_open']), ...$changes], $this->admin());
        $this->campaign->refresh();
    }
}
