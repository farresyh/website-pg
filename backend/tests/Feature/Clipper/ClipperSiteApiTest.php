<?php

namespace Tests\Feature\Clipper;

use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\Clip;
use App\Models\Clipper;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipTermsService;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Lottery;
use Tests\Support\ClipPayoutFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 8 (G1–G4, G6, G7): what the clipper site reads. Every figure is computed on the
 * server through the real seams; the clipper never sees the KOL fee or the platform's numbers (T19).
 * Rate RM2 per 1,000 views: 30,000 views = 6,000 sen.
 */
class ClipperSiteApiTest extends TestCase
{
    use ClipPayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpClipPayouts();
        config(['services.clippers.support_email' => 'business@pekangame.com']);
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    public function test_the_marketplace_shows_clip_terms_only_with_a_computed_status_and_order(): void
    {
        $almost = $this->openCampaign(['budget_sen' => 7_000, 'title' => 'Almost']);
        $this->earningClipIn($almost, 6_000); // 85% used
        $full = $this->openCampaign(['budget_sen' => 2_000, 'title' => 'Full']);
        $this->earningClipIn($full, 2_000);
        $closed = $this->openCampaign(['is_open' => false, 'title' => 'Closed']);
        $this->actingAsClipper($this->clipper);

        $cards = $this->getJson('/api/clipper/campaigns')->assertOk()->json('campaigns');

        $this->assertSame(['Best plays', 'Almost', 'Full'], array_column($cards, 'title')); // open first, then budget left; closed hidden
        $this->assertSame(['open', 'almost_full', 'budget_full'], array_column($cards, 'status'));
        $this->assertSame([85, 1_000, 1], [$cards[1]['budget_used_percent'], $cards[1]['budget_left_sen'], $cards[1]['your_clips']]);
        $this->assertNotContains($closed->id, array_column($cards, 'id'));
        // T19: nothing about the KOL fee, sales or profit.
        $this->assertSame([], array_diff(array_keys($cards[0]), ['id', 'title', 'kol_name', 'cover_image_url', 'hashtags', 'platforms', 'rate_per_1k_sen', 'min_views', 'max_per_clip_sen', 'budget_sen', 'budget_left_sen', 'budget_used_percent', 'status', 'your_clips']));
    }

    public function test_the_landing_page_lists_at_most_four_open_campaigns_without_signing_in(): void
    {
        $full = $this->openCampaign(['budget_sen' => 2_000]);
        $this->earningClipIn($full, 2_000);
        foreach (range(1, 4) as $i) {
            $this->openCampaign(['title' => "Open {$i}"]);
        }

        $cards = $this->getJson('/api/clipper/open-campaigns')->assertOk()->json('campaigns');

        $this->assertCount(4, $cards);
        $this->assertNotContains('budget_full', array_column($cards, 'status'));
        $this->assertArrayNotHasKey('your_clips', $cards[0]);
    }

    /** P1–P3: anyone reads every listed campaign and its brief; the source links need a sign-in. */
    public function test_the_public_campaign_pages_need_no_sign_in_and_hold_the_source_links_back(): void
    {
        foreach (range(1, 5) as $i) {
            $this->openCampaign();
        }
        $ended = $this->openCampaign();
        $ended->forceFill(['ended_at' => now()->subDays(2)])->save();
        $closed = $this->openCampaign(['is_open' => false]);

        $ids = array_column($this->getJson('/api/clipper/browse-campaigns')->assertOk()->json('campaigns'), 'id');
        $this->assertCount(6, $ids);
        $this->assertNotContains($ended->id, $ids);
        $this->assertNotContains($closed->id, $ids);

        $shown = $this->getJson("/api/clipper/browse-campaigns/{$this->campaign->id}")->assertOk()
            ->assertJsonPath('campaign.brief', 'Cut it.')->assertJsonPath('campaign.source_count', 1)->json('campaign');
        $this->assertSame([
            'id', 'title', 'kol_name', 'cover_image_url', 'hashtags', 'platforms', 'rate_per_1k_sen', 'min_views', 'max_per_clip_sen',
            'budget_sen', 'budget_left_sen', 'budget_used_percent', 'status', 'brief', 'must_include', 'source_count',
        ], array_keys($shown));

        $this->getJson("/api/clipper/browse-campaigns/{$ended->id}")->assertNotFound();
        $this->getJson("/api/clipper/browse-campaigns/{$closed->id}")->assertNotFound();
        $this->getJson('/api/clipper/browse-campaigns/999999')->assertNotFound();
    }

    public function test_a_campaign_page_shows_the_brief_and_only_this_clippers_clips(): void
    {
        $mine = $this->earningClip(6_000);
        $other = $this->clipper('Budi');
        $this->connect($other);
        $this->actingAsClipper($this->clipper);

        $this->getJson("/api/clipper/campaigns/{$this->campaign->id}")->assertOk()
            ->assertJsonPath('campaign.brief', 'Cut it.')
            ->assertJsonPath('campaign.hashtags', ['#PekanGame'])
            ->assertJsonPath('campaign.your_clips', 1)
            ->assertJsonCount(1, 'your_clips')->assertJsonPath('your_clips.0.id', $mine->id);

        // A campaign that never opened, or is closed and holds none of my clips, is not found.
        $closed = $this->openCampaign(['is_open' => false]);
        $this->getJson("/api/clipper/campaigns/{$closed->id}")->assertNotFound();
        // Closed, but I have clips there: still reachable from My clips.
        app(ClipTermsService::class)->save($this->campaign, [...$this->campaign->clipTerms->only(['title', 'kol_name', 'brief', 'source_links', 'hashtags', 'platforms', 'min_views', 'max_per_clip_sen', 'budget_sen', 'rate_per_1k_sen']), 'is_open' => false], AdminUser::factory()->superAdmin()->create());
        $this->getJson("/api/clipper/campaigns/{$this->campaign->id}")->assertOk()->assertJsonPath('campaign.status', 'closed');
    }

    public function test_the_money_ladder_follows_f3_through_a_payout(): void
    {
        // F3's worked example in sen: 100 earned, 20 of it in a clip awaiting review.
        $counting = $this->earningClip(8_000);
        $reviewed = $this->earningClip(2_000);
        app(ClipCreditService::class)->sendToReview($reviewed->id);
        $this->actingAsClipper($this->clipper);

        $ladder = fn () => $this->getJson('/api/clipper/overview')->assertOk()->json('ladder');
        $this->assertSame(['in_review_sen' => 2_000, 'ready_sen' => 8_000, 'still_counting_sen' => 8_000, 'in_payout_sen' => 0, 'paid_sen' => 0], $ladder());

        // The December ticket opens for 80 (Pending, not yet debited): Ready drops to 0.
        $this->at('2026-11-30 16:10:00');
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());
        $this->assertSame(8_000, $ticket->amount);
        $this->assertSame([2_000, 0, 8_000, 0], array_values(array_intersect_key($ladder(), array_flip(['in_review_sen', 'ready_sen', 'in_payout_sen', 'paid_sen']))));
        // "Of which still counting" is part of Ready: money already in a ticket is not in it.
        $this->assertSame(0, $ladder()['still_counting_sen']);

        // Approved: debited, still In payout; Ready stays 0.
        $admin = AdminUser::factory()->superAdmin()->create();
        app(WithdrawalPayoutService::class)->approve($ticket, $admin);
        $this->assertSame([0, 8_000, 0], [$ladder()['ready_sen'], $ladder()['in_payout_sen'], $ladder()['paid_sen']]);
        $this->assertNotNull($counting);
    }

    public function test_overview_metrics_and_next_payout(): void
    {
        $this->earningClip(6_000);
        $this->actingAsClipper($this->clipper);

        $this->getJson('/api/clipper/overview')->assertOk()
            ->assertJsonPath('metrics.views_30d', 30_000)
            ->assertJsonPath('metrics.earned_this_month_sen', 6_000)
            ->assertJsonPath('metrics.clips_submitted', 1)
            ->assertJsonPath('next_payout.period', '2026-12')
            ->assertJsonPath('next_payout.min_sen', 2_000)
            ->assertJsonPath('next_payout.method.bank_account_no', '••••7890')
            ->assertJsonPath('has_connected_account', true)
            ->assertJsonCount(1, 'recent_clips')
            ->assertJsonCount(1, 'your_campaigns');
    }

    public function test_status_carries_every_rule_the_site_shows(): void
    {
        $this->getJson('/api/clipper/status')->assertOk()->assertJson(['rules' => [
            'rate_min_sen' => 100, 'rate_max_sen' => 500, 'tracking_days' => 30, 'payout_first_day' => 1, 'payout_last_day' => 7,
            'default_rate_sen' => 100, 'default_min_views' => 5_000, 'default_max_per_clip_sen' => 10_000,
            'payout_min_my_sen' => 2_000, 'payout_min_foreign_sen' => 10_000, 'tt_fee_sen' => 1_468, 'platform_fee' => false,
            'support_email' => 'business@pekangame.com',
        ]]);
    }

    public function test_a_clipper_edits_their_profile_but_not_email_or_birth_date(): void
    {
        $other = $this->clipper('Budi');
        $other->forceFill(['phone' => '+62 812 0000 1111', 'phone_normalized' => '6281200001111'])->save();
        $this->actingAsClipper($this->clipper);
        $before = $this->getJson('/api/clipper/me')->json('clipper');

        $this->putJson('/api/clipper/profile', ['display_name' => 'Aina C', 'phone' => '+62 812-0000-1111', 'country' => 'id', 'language' => 'id'])
            ->assertJsonValidationErrors('phone');
        $this->putJson('/api/clipper/profile', ['display_name' => 'Aina C', 'phone' => '+60 12-999 8888', 'country' => 'SG', 'language' => 'en'])
            ->assertJsonValidationErrors('country');

        $after = $this->putJson('/api/clipper/profile', ['display_name' => 'Aina C', 'phone' => '+60 12-999 8888', 'country' => 'id', 'language' => 'ms', 'email' => 'new@x.test', 'date_of_birth' => '1990-01-01'])
            ->assertOk()->json('clipper');

        $this->assertSame(['Aina C', 'ID', 'ms', '+60129998888'], [$after['display_name'], $after['country'], $after['language'], $after['phone']]);
        $this->assertSame([$before['email'], $before['date_of_birth'], 'password'], [$after['email'], $after['date_of_birth'], $after['sign_in_method']]);
    }

    public function test_my_clips_filters_counts_and_the_day_a_clip_went_missing(): void
    {
        $counting = $this->earningClip(6_000);
        $gone = $this->earningClip(2_000);
        FakeClipPlatform::delete('tiktok', $gone->video_id);
        foreach (['2026-11-10 17:10:00', '2026-11-11 05:20:00'] as $at) {
            $this->at($at);
            app(ClipTrackingService::class)->run();
        }
        $this->actingAsClipper($this->clipper);

        $this->getJson('/api/clipper/clips')->assertOk()
            ->assertJsonPath('counts', ['all' => 2, 'counting' => 1, 'in_review' => 0, 'final' => 0, 'unavailable' => 1]);
        $this->getJson('/api/clipper/clips?tab=unavailable')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $gone->id)->assertJsonPath('data.0.unavailable_day', 2);
        $this->getJson('/api/clipper/clips?sort=earned')->assertJsonPath('data.0.id', $counting->id);
        $this->getJson('/api/clipper/clips?q=nothing-like-this')->assertJsonCount(0, 'data');
        $this->getJson('/api/clipper/clips?platform=youtube')->assertJsonCount(0, 'data');
        $this->getJson('/api/clipper/clips?tab=bogus')->assertJsonValidationErrors('tab');
    }

    /** A clip in `$campaign` that has earned `$sen` through one real check. */
    private function earningClipIn(Campaign $campaign, int $sen): Clip
    {
        $original = $this->campaign;
        $this->campaign = $campaign;
        $this->at(now()->addMinutes(10)->toDateTimeString());
        try {
            return $this->earningClip($sen);
        } finally {
            $this->campaign = $original;
        }
    }
}
