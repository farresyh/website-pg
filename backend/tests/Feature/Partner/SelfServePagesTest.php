<?php

namespace Tests\Feature\Partner;

use App\Models\PartnerApplication;
use App\Models\ResellerTier;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SelfServeFixtures;
use Tests\TestCase;

/**
 * ADR-133 2026-12-23 addendum, decisions 2–5 (item 234 PR 3): what the onboarding pages read: the
 * sign-in link, the jump from the email confirmation to the documents, the tiers offered with their
 * first top-up, and the unfinished payment to continue.
 */
class SelfServePagesTest extends TestCase
{
    use RefreshDatabase;
    use SelfServeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSelfServe();
        config(['services.reseller_portal.url' => 'https://portal.test']);
    }

    private function token(PartnerApplication $application): string
    {
        $token = Str::random(64);
        $application->update(['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDays(14)]);

        return $token;
    }

    public function test_the_status_names_the_portal_sign_in(): void
    {
        $this->getJson('/api/onboarding/status')->assertOk()->assertJsonPath('portal_login_url', 'https://portal.test/login');
    }

    public function test_confirming_a_self_serve_email_leads_straight_to_the_documents(): void
    {
        $verify = Str::random(64);
        PartnerApplication::query()->create([
            'status' => 'email_pending', 'source' => 'public', 'self_serve' => true, 'password' => 'secret-pass-1',
            'applicant_type' => 'individual', 'owner_name' => 'Aina', 'email' => 'aina@example.test', 'active_email' => 'aina@example.test',
            'phone' => '0123456789', 'token_hash' => hash('sha256', $verify), 'token_expires_at' => now()->addDay(),
        ]);

        $url = $this->postJson('/api/onboarding/verify-email', ['token' => $verify])->assertOk()->json('onboarding_url');

        $this->assertStringStartsWith('https://onboarding.test/onboard/', $url);
        $this->getJson('/api/onboarding/stage-two/'.basename($url))->assertOk()->assertJsonPath('step', 'documents');
    }

    public function test_the_documents_step_offers_only_self_serve_tiers_with_their_first_topup_and_no_markup(): void
    {
        ResellerTier::query()->create(['name' => 'Tier A', 'markup_percent' => 4, 'is_active' => true, 'sort_order' => 1]);
        $application = $this->readyApplication();

        $response = $this->getJson('/api/onboarding/stage-two/'.$this->token($application))->assertOk()
            ->assertJsonPath('self_serve', true)
            ->assertJsonPath('step', 'pay')
            ->assertJsonPath('pending_payment', null);

        $this->assertSame(['Tier S' => 100_00, 'Tier SS' => 300_00], collect($response->json('tiers'))->pluck('first_topup_sen', 'name')->all());
        $this->assertStringNotContainsString('markup', $response->getContent());
        $this->assertIsArray($response->json('samples'));
    }

    public function test_an_unfinished_first_payment_can_be_continued(): void
    {
        $application = $this->readyApplication();
        $attempt = $this->pay($application, $this->tierS);
        $this->assertSame(WalletTopupAttemptStatus::Pending->value, $attempt->status->value ?? $attempt->status);

        $this->getJson('/api/onboarding/stage-two/'.$this->token($application->fresh()))->assertOk()
            ->assertJsonPath('step', 'payment_pending')
            ->assertJsonPath('pending_payment.checkout_url', $attempt->checkout_url)
            ->assertJsonPath('pending_payment.amount_sen', 100_00)
            ->assertJsonPath('pending_payment.tier_name', 'Tier S');
    }

    public function test_the_onboarding_sign_in_answers_with_the_page_to_open(): void
    {
        $application = $this->readyApplication();
        $application->update(['password' => 'secret-pass-1']);

        $url = $this->postJson('/api/affiliate/login', ['email' => 'aina@example.test', 'password' => 'secret-pass-1'])
            ->assertOk()->assertJsonPath('onboarding', true)->json('onboarding_url');

        $this->assertStringStartsWith('https://onboarding.test/onboard/', $url);
    }
}
