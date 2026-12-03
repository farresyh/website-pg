<?php

namespace Tests\Feature\Clip;

use App\Jobs\SendClipperEmailJob;
use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\PlatformSettings;
use App\Models\Withdrawal;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipReviewService;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clipper\ClipperAccountService;
use App\Services\Clipper\ClipperBankDetailsService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Lottery;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 6: the monthly clipper payout plan (decision 38, S13, W1, W2, W5). Credits are made
 * through the real tracking seam at RM2 per 1,000 views (30,000 views = 6,000 sen). Clips X and Y
 * earn 6,000 sen each in November; the cut-off is 1 Dec 00:00 MYT (30 Nov 16:00 UTC).
 */
class ClipperPayoutPlanTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private Campaign $campaign;

    private Clipper $clipper;

    private ClipperPlatformAccount $account;

    private CarbonImmutable $cutoff;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-10 04:00:00'));
        $this->cutoff = CarbonImmutable::parse('2026-11-30 16:00:00');
        config(['clip.drivers.tiktok' => 'fake']);
        Bus::fake([SendClipReviewEmailJob::class, SendClipperEmailJob::class]);
        Http::fake();
        Lottery::alwaysLose();
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0, 'clip_review_earnings_sen' => 1_000_000, 'clip_spike_hold_sen' => 1_000_000]);
        $this->campaign = $this->openCampaign();
        $this->clipper = $this->clipper();
        $this->account = $this->connect($this->clipper);
        $this->bank($this->clipper);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-10 05:00:00'));
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    private function bank(Clipper $clipper, string $country = 'MY'): void
    {
        app(ClipperBankDetailsService::class)->change($clipper, [
            'legal_name' => 'Aina binti Ali', 'bank_name' => $country === 'MY' ? 'Maybank' : 'BCA', 'bank_account_no' => '1234567890',
            'bank_account_holder' => 'AINA BINTI ALI', 'bank_country' => $country, 'swift_bic' => $country === 'MY' ? null : 'CENAIDJA',
        ], $clipper->login()->firstOrFail());
    }

    /** A clip that has earned `$sen` through one real check. */
    private function earningClip(int $sen): Clip
    {
        $id = $this->tiktokId(CarbonImmutable::now()->subMinutes(5));
        FakeClipPlatform::publish($this->account, $id, 'Savage #PekanGame', views: $sen * 5);
        $clip = app(ClipSubmissionService::class)->submit($this->clipper, $this->campaign, $this->tiktokLink($id), true);
        app(ClipTrackingService::class)->run();
        $this->assertSame($sen, app(ClipCreditService::class)->netCreditedSen($clip->id));

        return $clip;
    }

    private function at(string $utc): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($utc));
    }

    private function review(Clip $clip, bool $approve): void
    {
        app(ClipReviewService::class)->decide($clip->refresh(), AdminUser::factory()->superAdmin()->create(), $approve, $approve ? null : 'Bought views', $approve, null);
    }

    private function plan(): array
    {
        return app(ClipperPayoutService::class)->plan($this->clipper->refresh());
    }

    public function test_a_clipper_with_no_review_pending_is_paid_the_cutoff_balance(): void
    {
        $this->earningClip(6_000);
        $this->earningClip(6_000);

        $this->at('2026-11-30 16:10:00');
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());

        $this->assertNotNull($ticket);
        $this->assertSame(12_000, $ticket->amount);
        $this->assertSame('2026-12', $ticket->payout_period);
        $this->assertSame(WithdrawalStatus::Pending, $ticket->status);
        $this->assertSame(LedgerOwnerType::Clipper->value, $ticket->owner_type);
        $this->assertSame(['Maybank', '1234567890', 'AINA BINTI ALI', 'Aina binti Ali', 'MY', null, 0], [
            $ticket->bank_name, $ticket->bank_account_no, $ticket->bank_account_holder, $ticket->payee_legal_name, $ticket->bank_country, $ticket->swift_bic, $ticket->transfer_fee_sen,
        ]);
        Bus::assertDispatched(SendClipperEmailJob::class, fn ($job) => str_contains($job->copy['body'], 'RM120.00'));

        $this->assertNull(app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh()), 'one ticket per month');
        $this->assertSame('already_opened', $this->plan()['skip']);
    }

    public function test_credits_of_a_clip_awaiting_review_wait(): void
    {
        $x = $this->earningClip(6_000);
        $this->earningClip(6_000);
        app(ClipCreditService::class)->sendToReview($x->id);

        $this->at('2026-11-30 16:10:00');
        $plan = $this->plan();

        $this->assertSame([12_000, 6_000, 6_000], [$plan['balance_cutoff'], $plan['reserve_cutoff'], $plan['amount']]);
    }

    public function test_a_review_approved_after_the_cutoff_but_before_the_run_is_paid(): void
    {
        $x = $this->earningClip(6_000);
        $this->earningClip(6_000);
        app(ClipCreditService::class)->sendToReview($x->id);

        $this->at('2026-11-30 16:05:00');
        $this->review($x, approve: true);
        $this->at('2026-11-30 16:10:00');

        $this->assertSame(12_000, $this->plan()['amount']);
    }

    public function test_a_review_opened_after_the_cutoff_holds_that_clips_earlier_credits(): void
    {
        $x = $this->earningClip(6_000);
        $this->earningClip(6_000);

        $this->at('2026-11-30 16:05:00');
        app(ClipCreditService::class)->sendToReview($x->id);
        $this->at('2026-11-30 16:10:00');

        $this->assertSame(6_000, $this->plan()['amount']);
    }

    public function test_a_reversal_after_the_cutoff_lowers_the_payout(): void
    {
        $x = $this->earningClip(6_000);
        $y = $this->earningClip(6_000);
        app(ClipCreditService::class)->sendToReview($x->id);
        app(ClipCreditService::class)->sendToReview($y->id);
        $this->at('2026-11-28 00:00:00');
        $this->review($y, approve: true);

        $this->at('2026-11-30 16:05:00');
        app(ClipCreditService::class)->sendToReview($y->id);
        $this->review($y, approve: false); // Y rejected after the cut-off: 6,000 reversed

        $this->at('2026-11-30 16:10:00');
        $plan = $this->plan();
        // min(12,000 − 6,000, 6,000 − 6,000): only X is left, and X still waits for review.
        $this->assertSame(0, $plan['amount']);
        $this->assertSame('below_min', $plan['skip']);
    }

    public function test_credits_after_the_cutoff_wait_for_next_month(): void
    {
        $this->earningClip(6_000);

        $this->at('2026-11-30 16:05:00');
        $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00');

        $this->assertSame([6_000, 12_000, 6_000], [$this->plan()['balance_cutoff'], $this->plan()['balance_now'], $this->plan()['amount']]);
    }

    public function test_below_the_malaysian_minimum_waits(): void
    {
        $this->earningClip(4_000);
        $this->at('2026-11-30 16:10:00');

        $this->assertSame('below_min', $this->plan()['skip']);
        $this->assertNull(app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh()));
    }

    public function test_a_clawback_to_a_negative_balance_pays_nothing(): void
    {
        app(LedgerService::class)->clawback(LedgerOwnerType::Clipper, $this->clipper->id, 1_500, 'clip_reversal', 'clip', 999, null, 'test');
        $this->at('2026-11-30 16:10:00');

        $this->assertSame([-1_500, 0, 'below_min'], [$this->plan()['balance_now'], $this->plan()['amount'], $this->plan()['skip']]);
    }

    public function test_a_foreign_bank_needs_rm100_and_carries_the_tt_fee(): void
    {
        $this->bank($this->clipper, 'ID');
        $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00');
        $this->assertSame(['below_min', 10_000, 1_468], [$this->plan()['skip'], $this->plan()['min'], $this->plan()['transfer_fee']]);

        $this->at('2026-11-20 00:00:00');
        $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00');
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());

        $this->assertSame([12_000, 1_468, 'ID', 'CENAIDJA'], [$ticket->amount, $ticket->transfer_fee_sen, $ticket->bank_country, $ticket->swift_bic]);
    }

    public function test_no_bank_and_suspended_clippers_get_no_ticket(): void
    {
        $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00');
        app(ClipperAccountService::class)->suspend($this->clipper->refresh(), 'Bought views');
        $this->assertSame('suspended', $this->plan()['skip']);

        $other = $this->clipper('Budi');
        $this->assertSame('no_bank', app(ClipperPayoutService::class)->plan($other->refresh())['skip']);
    }

    public function test_the_worklist_shows_who_got_no_ticket_and_why(): void
    {
        $x = $this->earningClip(6_000);
        app(ClipCreditService::class)->sendToReview($x->id);
        $this->earningClip(4_000);
        $this->at('2026-11-30 16:10:00');

        $list = app(ClipperPayoutService::class)->worklist();

        $this->assertSame('2026-12', $list['period']);
        $this->assertSame(1, $list['below_min']['count']);
        $this->assertSame(10_000, $list['below_min']['balance']);
        $this->assertSame(6_000, $list['below_min']['held_for_review']);
        $this->assertSame([], $list['skipped']);
        $this->assertSame(0, Withdrawal::query()->count());
    }
}
