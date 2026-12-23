<?php

namespace Tests\Feature\Partner;

use App\Models\AffiliateUser;
use App\Models\PartnerApplication;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\ResellerWalletTierChange;
use App\Services\PartnerApplication\PartnerApplicationDocuments;
use App\Services\PartnerApplication\PartnerApplicationStatus as Status;
use App\Services\Reseller\InvalidWalletTopupAmountException;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Reseller\ResellerWalletTopupService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Services\Reseller\WalletTopupEndCause;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Support\SelfServeFixtures;
use Tests\TestCase;

/**
 * ADR-133 2026-12-23 addendum, decisions 4–8: pressing Pay provisions the reseller with the chosen
 * tier and starts the first top-up at that tier's fixed amount; the first paid top-up opens the
 * account with the tier it paid for.
 */
class SelfServeSignupTest extends TestCase
{
    use RefreshDatabase;
    use SelfServeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSelfServe();
    }

    public function test_pay_provisions_the_reseller_with_the_tier_and_starts_the_first_topup_at_its_amount(): void
    {
        $application = $this->readyApplication();
        $invitesBefore = count(Http::recorded());

        $attempt = $this->pay($application, $this->tierS);

        $application->refresh();
        $reseller = Reseller::query()->findOrFail($application->reseller_id);
        $this->assertSame(Status::AwaitingPayment, $application->status);
        $this->assertSame($this->tierS->id, $reseller->reseller_tier_id);
        $this->assertSame(100_00, $attempt->amount_sen);
        $this->assertSame(101_00, $attempt->total_charged_sen, 'the FPX fee is on top, borne by the reseller');
        $this->assertSame($this->tierS->id, $attempt->first_tier_id);
        $this->assertSame(WalletTopupAttemptStatus::Pending, $attempt->status);
        $this->assertNotNull($application->submitted_at);
        $this->assertNull(AffiliateUser::query()->where('owner_id', $reseller->id)->value('password'));
        $this->assertCount($invitesBefore, Http::recorded(), 'no set-password email before the payment');
        $this->assertSame(1, ResellerWalletTierChange::query()->where('reseller_id', $reseller->id)->count());
    }

    public function test_pay_refuses_an_application_that_is_not_self_serve_and_changes_nothing(): void
    {
        $application = $this->readyApplication(selfServe: false);

        $this->expectException(ValidationException::class);
        try {
            $this->pay($application, $this->tierS);
        } finally {
            $this->assertSame(Status::Invited, $application->fresh()->status);
            $this->assertSame(0, Reseller::query()->count());
        }
    }

    public function test_pay_refuses_missing_documents_and_a_tier_not_offered(): void
    {
        $application = $this->readyApplication();
        $hidden = ResellerTier::query()->create(['name' => 'Tier A', 'markup_percent' => 3, 'is_active' => true, 'sort_order' => 0]);

        try {
            $this->pay($application, $hidden);
            $this->fail('a tier without a first amount was offered');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reseller_tier_id', $e->errors());
        }

        $application->documents()->where('kind', 'ssm')->get()->each(fn ($d) => app(PartnerApplicationDocuments::class)->delete($d));
        try {
            $this->pay($application, $this->tierS);
            $this->fail('pay went ahead without every document');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('documents.ssm', $e->errors());
        }

        $this->assertSame(0, Reseller::query()->count());
    }

    public function test_choosing_another_tier_before_paying_switches_it_at_once(): void
    {
        $application = $this->readyApplication();
        $first = $this->pay($application, $this->tierS);
        app(ResellerWalletService::class)->markEnded($first->fresh(), WalletTopupEndCause::PortalCancel);

        $second = $this->pay($application, $this->tierSS);

        $reseller = Reseller::query()->findOrFail($application->fresh()->reseller_id);
        $this->assertSame($this->tierSS->id, $reseller->reseller_tier_id);
        $this->assertSame(300_00, $second->amount_sen);
        $this->assertSame(1, Reseller::query()->count(), 'one application, one account');
        $history = ResellerWalletTierChange::query()->where('reseller_id', $reseller->id)->get();
        $this->assertCount(1, $history, 'no change waits for the 1st');
        $this->assertSame($this->tierSS->id, $history->first()->to_tier_id);
    }

    public function test_the_first_paid_topup_opens_the_account_invites_and_alerts(): void
    {
        $application = $this->readyApplication();
        $attempt = $this->pay($application, $this->tierS);

        $this->paid($attempt);

        $application->refresh();
        $reseller = Reseller::query()->findOrFail($application->reseller_id);
        $this->assertSame(Status::Approved, $application->status);
        $this->assertNull($application->active_email);
        $this->assertNull($application->token_hash);
        $this->assertNotNull($application->decided_at);
        $this->assertSame(100_00, $this->balance($reseller));
        $this->assertSame($this->tierS->id, $reseller->reseller_tier_id);
        $bodies = Http::recorded()->map(fn ($pair) => (string) ($pair[0]['html'] ?? ''))->implode("\n");
        $this->assertStringContainsString('set-password', $bodies, 'the set-password email goes out once paid');
    }

    public function test_the_tier_paid_for_wins_over_a_later_choice(): void
    {
        $application = $this->readyApplication();
        $s = $this->pay($application, $this->tierS);
        // The S checkout stays payable at the bank while the applicant switches to SS.
        $s->update(['status' => WalletTopupAttemptStatus::Expired->value]);
        $this->pay($application, $this->tierSS);

        $this->paid($s);

        $reseller = Reseller::query()->findOrFail($application->fresh()->reseller_id);
        $this->assertSame($this->tierS->id, $reseller->reseller_tier_id, 'RM100 paid buys Tier S, never SS');
        $this->assertSame($this->tierS->id, ResellerWalletTierChange::query()->where('reseller_id', $reseller->id)->sole()->to_tier_id);
    }

    public function test_a_second_late_first_payment_credits_but_keeps_the_tier(): void
    {
        $application = $this->readyApplication();
        $s = $this->pay($application, $this->tierS);
        $s->update(['status' => WalletTopupAttemptStatus::Expired->value]);
        $ss = $this->pay($application, $this->tierSS);

        $this->paid($ss);
        $this->paid($s);

        $reseller = Reseller::query()->findOrFail($application->fresh()->reseller_id);
        $this->assertSame(400_00, $this->balance($reseller), 'paid money always credits');
        $this->assertSame($this->tierSS->id, $reseller->reseller_tier_id);
    }

    public function test_pay_after_the_account_is_open_is_refused(): void
    {
        $application = $this->readyApplication();
        $this->paid($this->pay($application, $this->tierS));

        $this->expectException(ValidationException::class);
        $this->pay($application, $this->tierSS);
    }

    public function test_initiate_refuses_a_first_topup_whose_amount_is_not_the_tiers(): void
    {
        $application = $this->readyApplication();
        $this->paid($this->pay($application, $this->tierS));
        $reseller = Reseller::query()->findOrFail($application->fresh()->reseller_id);

        $this->expectException(InvalidWalletTopupAmountException::class);
        app(ResellerWalletTopupService::class)->initiate($reseller, 50_00, 'fpx', [], firstTier: $this->tierSS);
    }

    public function test_the_pay_route_charges_the_tiers_amount_whatever_the_client_sends(): void
    {
        $application = $this->readyApplication();
        $token = str_repeat('a', 64);
        $application->update(['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);

        $this->postJson("/api/onboarding/stage-two/{$token}/pay", [
            'consent' => true, 'reseller_tier_id' => $this->tierSS->id, 'channel_code' => 'fpx', 'amount_sen' => 10_00,
        ])->assertCreated()->assertJson(['amount_sen' => 300_00, 'total_charged_sen' => 301_00]);

        $this->getJson("/api/onboarding/stage-two/{$token}")->assertOk()->assertJson(['status' => 'awaiting_payment']);
    }

    public function test_an_unpaid_self_serve_account_closed_long_ago_has_its_documents_pruned(): void
    {
        $application = $this->readyApplication();
        $this->pay($application, $this->tierS);
        $reseller = Reseller::query()->findOrFail($application->fresh()->reseller_id);
        $reseller->delete();
        Reseller::withTrashed()->whereKey($reseller->id)->update(['deleted_at' => now()->subDays(91)]);

        $this->artisan('app:prune-partner-applications')->assertSuccessful();

        $this->assertNull(PartnerApplication::query()->find($application->id));
    }
}
