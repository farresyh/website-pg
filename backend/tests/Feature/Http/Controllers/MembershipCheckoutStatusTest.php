<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Membership;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Membership\MembershipSessionTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * ADR-022 multi-gateway review addendum, decision 8: a member coming back
 * from the wallet asks the server, which asks the attempt's own gateway
 * once, so a missed webhook never leaves a paid member waiting for the
 * daily sweep.
 */
class MembershipCheckoutStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.hitpay.api_key' => 'key-123', 'services.hitpay.salt' => 'salt-abc']);
    }

    private function attempt(): MembershipCheckoutAttempt
    {
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();

        return MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen,
            'total_charged_sen' => $plan->fee_sen + 19,
            'channel_code' => 'tng_a',
            'gateway' => 'hitpay',
            'subscription_number' => 'MS-TEST1',
            'idempotency_key' => 'idem-1',
            'payment_ref' => 'req-1',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);
    }

    private function ask(): TestResponse
    {
        $token = app(MembershipSessionTokenService::class)->issue($this->primaryAffiliate()->id, 'member@example.com');

        return $this->getJson('/api/membership/checkout-status', ['Authorization' => "Bearer {$token}"]);
    }

    private function hitpayAnswers(array $request): void
    {
        Http::fake(['api.hit-pay.com/v1/payment-requests/req-1' => Http::response(array_merge(['id' => 'req-1', 'currency' => 'myr'], $request))]);
    }

    public function test_a_paid_request_activates_the_membership_on_return(): void
    {
        $attempt = $this->attempt();
        $amount = sprintf('%d.%02d', intdiv($attempt->total_charged_sen, 100), $attempt->total_charged_sen % 100);
        $this->hitpayAnswers(['status' => 'completed', 'amount' => $amount, 'payments' => [['status' => 'succeeded', 'fees' => '0.19', 'created_at' => '2026-12-05T10:00:00+08:00']]]);

        $this->ask()->assertOk()->assertJsonPath('status', 'paid');

        $this->assertTrue(Membership::query()->where('email', 'member@example.com')->exists());
    }

    public function test_a_failure_the_customer_can_still_retry_leaves_the_attempt_pending(): void
    {
        $this->attempt();
        $this->hitpayAnswers(['status' => 'failed', 'amount' => '1.00']);

        $this->ask()->assertOk()->assertJsonPath('status', 'pending');
    }

    public function test_an_expired_request_reads_as_failed(): void
    {
        $this->attempt();
        $this->hitpayAnswers(['status' => 'expired', 'amount' => '1.00']);

        $this->ask()->assertOk()->assertJsonPath('status', 'failed');
    }

    public function test_it_needs_a_session(): void
    {
        $this->getJson('/api/membership/checkout-status')->assertUnauthorized();
    }
}
