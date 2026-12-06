<?php

namespace Tests\Support;

use App\Jobs\SendClipperEmailJob;
use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipReviewService;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clipper\ClipperBankDetailsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Lottery;

/**
 * ADR-148 PR 6: a clipper with a bank, earning through the real tracking seam at RM2 per 1,000
 * views (30,000 views = 6,000 sen), in November 2026. Reviews are off unless a test opens one.
 */
trait ClipPayoutFixtures
{
    use ClipFixtures;

    private Campaign $campaign;

    private Clipper $clipper;

    private ClipperPlatformAccount $account;

    private function setUpClipPayouts(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-10 04:00:00'));
        config(['clip.drivers.tiktok' => 'fake']);
        Bus::fake([SendClipReviewEmailJob::class, SendClipperEmailJob::class]);
        Http::fake();
        Lottery::alwaysLose();
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0, 'clip_review_earnings_sen' => 1_000_000, 'clip_spike_hold_sen' => 1_000_000]);
        $this->campaign = $this->openCampaign(['budget_sen' => 100_000]);
        $this->clipper = $this->clipper();
        $this->account = $this->connect($this->clipper);
        $this->bank($this->clipper);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-10 05:00:00'));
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
        // Due at once without moving the clock (the payout tests pin cut-off times): as if the
        // submit's own query had been 12 hours ago.
        $clip->forceFill(['last_checked_at' => now()->subHours(12)])->save();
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

    /** Send to review and reject: everything the clip earned is reversed (decision 37). */
    private function reject(Clip $clip): void
    {
        app(ClipCreditService::class)->sendToReview($clip->id);
        $this->review($clip, approve: false);
    }
}
