<?php

namespace Tests\Feature\Http\Controllers\Webhooks;

use App\Jobs\FulfillOrderJob;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PaymentGateway as PaymentGatewayRecord;
use App\Models\Supplier;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\HitPay\HitPayCredentials;
use App\Services\Payment\PaymentGatewayCredentials;
use App\Services\Pricing\FeeRounding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** ADR-022 2026-12-04 addendum, decisions 10, 12, 13: verify, parse, route by (hitpay, our reference); one controller for every gateway since the multi-gateway review's decision 10. */
class HitPayWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.hitpay.salt' => 'salt-abc', 'services.hitpay.api_key' => 'key-123']);
        Queue::fake();
    }

    private function order(array $overrides = []): Order
    {
        return Order::query()->create(array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-HITPAY1',
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'supplier_id' => Supplier::query()->firstOrCreate(['slug' => 'gamevion'], ['name' => 'Gamevion', 'api_config' => [], 'currency' => 'MYR'])->id,
            'supplier_product_ref' => 'FFP5',
            'cost_price' => 900, 'standard_selling_price' => 900, 'selling_price' => 1000, 'transaction_fee' => 19, 'final_amount' => 1019,
            'platform_profit' => 100, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Pending->value, 'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_gateway' => 'hitpay', 'payment_ref' => 'req-1',
        ], $overrides));
    }

    private function deliver(array $payload, string $salt = 'salt-abc'): TestResponse
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/webhooks/hitpay', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_HITPAY_SIGNATURE' => hash_hmac('sha256', $body, $salt),
        ], content: $body);
    }

    private function completed(array $overrides = []): array
    {
        return array_merge([
            'id' => 'req-1', 'status' => 'completed', 'reference_number' => 'PG-HITPAY1', 'amount' => '10.19', 'currency' => 'myr',
            'payments' => [['id' => 'ch-1', 'status' => 'succeeded', 'amount' => '10.19', 'fees' => '0.19', 'created_at' => '2026-12-05T10:00:00+08:00']],
        ], $overrides);
    }

    public function test_a_completed_request_pays_its_order_and_queues_fulfilment(): void
    {
        $order = $this->order();

        $this->deliver($this->completed())->assertOk();

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        Queue::assertPushed(FulfillOrderJob::class);
    }

    public function test_a_late_charge_for_a_gone_request_pays_by_our_reference(): void
    {
        $order = $this->order();

        $this->deliver([
            'id' => 'ch-1', 'status' => 'succeeded', 'amount' => 10.19, 'currency' => 'myr', 'fixed_fee' => 0, 'discount_fee' => 0.19,
            'all_inclusive_fee' => 0.19, 'payment_request_id' => 'req-1', 'order_reference_number' => 'PG-HITPAY1',
        ])->assertOk();

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_a_bad_signature_is_rejected(): void
    {
        $order = $this->order();

        $this->deliver($this->completed(), 'forged')->assertUnauthorized();

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    public function test_a_chip_order_with_the_same_reference_is_never_paid_by_hitpay(): void
    {
        $order = $this->order(['payment_gateway' => 'chip']);

        $this->deliver($this->completed())->assertNotFound();

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    public function test_a_wrong_amount_never_pays(): void
    {
        $order = $this->order();

        $this->deliver($this->completed(['amount' => '1.00']));

        $this->assertNotSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_anything_not_paid_is_ignored(): void
    {
        $order = $this->order();

        $this->deliver($this->completed(['status' => 'failed']))->assertOk()->assertJsonPath('message', 'ignored');

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    /** Touch 'n Go is offered to Membership too: a paid HitPay request pays the subscription attempt. */
    public function test_a_completed_request_pays_a_membership_attempt(): void
    {
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen,
            'total_charged_sen' => $plan->fee_sen + 38,
            'channel_code' => 'tng_a',
            'gateway' => 'hitpay',
            'subscription_number' => 'MS-HITPAY1',
            'idempotency_key' => 'idem-hp-1',
            'payment_ref' => 'req-m1',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);
        $amount = number_format(($plan->fee_sen + 38) / 100, 2, '.', '');

        $this->deliver($this->completed([
            'id' => 'req-m1', 'reference_number' => 'MS-HITPAY1', 'amount' => $amount,
            'payments' => [['id' => 'ch-m1', 'status' => 'succeeded', 'amount' => $amount, 'fees' => '0.38', 'created_at' => '2026-12-05T10:00:00+08:00']],
        ]))->assertOk();

        $this->assertSame(MembershipCheckoutAttemptStatus::Paid, $attempt->fresh()->status);
    }

    /** Decision 10: the one route takes only the factory's declared gateways. */
    public function test_a_gateway_nobody_declared_has_no_webhook(): void
    {
        $this->postJson('/api/webhooks/xendit', ['status' => 'completed'])->assertNotFound();
    }

    /**
     * Seen on prod 2026-12-05: a charge event with no reference at all got
     * 404 and was retried. Its payment request id is the order's payment
     * ref, so it matches on that (the shape is the real one: no reference
     * fields, no `all_inclusive_fee`).
     */
    public function test_a_charge_with_no_reference_matches_on_its_payment_request_id(): void
    {
        $order = $this->order();

        $this->deliver([
            'id' => 'ch-1', 'status' => 'succeeded', 'amount' => 10.19, 'currency' => 'myr', 'fixed_fee' => 0, 'discount_fee' => 0.19,
            'payment_request_id' => 'req-1',
        ])->assertOk();

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);

        // Its twin, after the request event already paid it, is a repeat, not a 404.
        $this->deliver(['id' => 'ch-1', 'status' => 'succeeded', 'amount' => 10.19, 'currency' => 'myr', 'fixed_fee' => 0, 'discount_fee' => 0.19, 'payment_request_id' => 'req-1'])
            ->assertOk()->assertJson(['message' => 'already processed']);
    }

    /** The fallback never widens the match: another payment id, or none, still finds nothing. */
    public function test_a_charge_with_no_reference_and_another_payment_id_matches_nothing(): void
    {
        $order = $this->order();

        $this->deliver(['id' => 'ch-9', 'status' => 'succeeded', 'amount' => 10.19, 'currency' => 'myr', 'payment_request_id' => 'req-other'])->assertNotFound();
        $this->deliver(['id' => 'ch-9', 'status' => 'succeeded', 'amount' => 10.19, 'currency' => 'myr', 'payment_request_id' => ''])->assertNotFound();

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    /** The same fallback for a membership attempt: its stored payment ref is the request id. */
    public function test_a_charge_with_no_reference_pays_a_membership_attempt_by_its_payment_ref(): void
    {
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id, 'email' => 'member@example.com', 'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen, 'total_charged_sen' => $plan->fee_sen + 38, 'channel_code' => 'tng_a', 'gateway' => 'hitpay',
            'subscription_number' => 'MS-HITPAY2', 'idempotency_key' => 'idem-hp-2', 'payment_ref' => 'req-m2',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);

        $this->deliver([
            'id' => 'ch-m2', 'status' => 'succeeded', 'amount' => number_format(($plan->fee_sen + 38) / 100, 2, '.', ''), 'currency' => 'myr',
            'fixed_fee' => 0, 'discount_fee' => 0.38, 'payment_request_id' => 'req-m2',
        ])->assertOk();

        $this->assertSame(MembershipCheckoutAttemptStatus::Paid, $attempt->fresh()->status);
    }

    /** Curlec addendum, decision 15: an applied paid event stamps the gateway, for the webhook-silence watch. */
    public function test_an_applied_paid_event_stamps_the_gateway(): void
    {
        $this->order();

        $this->deliver($this->completed())->assertOk();

        $this->assertNotNull(PaymentGatewayRecord::query()->where('gateway_key', 'hitpay')->value('last_paid_webhook_at'));
    }

    public function test_the_stamp_never_touches_stored_credentials(): void
    {
        PaymentGatewayRecord::query()->create(['gateway_key' => 'hitpay', 'api_config' => ['api_key' => 'key-123', 'salt' => 'salt-abc']]);
        $this->order();

        $this->deliver($this->completed())->assertOk();

        $this->assertSame(['api_key' => 'key-123', 'salt' => 'salt-abc'], PaymentGatewayRecord::query()->where('gateway_key', 'hitpay')->first()->api_config);
    }

    /** Decision 14: a gateway that keeps its webhook on after failures still gets today's answer. */
    public function test_an_unmatched_event_is_still_a_404_for_a_gateway_that_retries(): void
    {
        $this->deliver($this->completed(['reference_number' => 'PG-NOPE', 'id' => 'req-9']))->assertNotFound();
        $this->assertNull(PaymentGatewayRecord::query()->where('gateway_key', 'hitpay')->value('last_paid_webhook_at'));
    }

    /** Decision 14: a gateway that switches its webhook off after failures is answered 2xx, and we are alerted. */
    public function test_an_unmatched_event_is_acknowledged_and_alerted_for_a_gateway_that_switches_its_webhook_off(): void
    {
        $this->declareHitPayDisablesWebhooks();
        $alerts = [];
        $alerter = Mockery::mock(BackupFailureAlerter::class);
        $alerter->shouldReceive('alert')->andReturnUsing(function (string $context, string $message) use (&$alerts) {
            $alerts[] = [$context, $message];
        });
        $this->app->instance(BackupFailureAlerter::class, $alerter);

        $this->deliver($this->completed(['reference_number' => 'PG-NOPE', 'id' => 'req-9']))->assertOk()->assertJson(['message' => 'acknowledged, not applied']);

        $this->assertCount(1, $alerts);
        $this->assertSame('Payment webhook not applied', $alerts[0][0]);
        $this->assertStringContainsString('PG-NOPE', $alerts[0][1]);
    }

    public function test_a_bad_signature_is_still_refused_for_a_gateway_that_switches_its_webhook_off(): void
    {
        $this->declareHitPayDisablesWebhooks();

        $this->deliver($this->completed(), 'forged')->assertUnauthorized();
    }

    private function declareHitPayDisablesWebhooks(): void
    {
        $real = $this->app->make(HitPayCredentials::class);
        $this->app->bind(HitPayCredentials::class, fn () => new class($real) implements PaymentGatewayCredentials
        {
            public function __construct(private readonly HitPayCredentials $real) {}

            public function gatewayKey(): string
            {
                return $this->real->gatewayKey();
            }

            public function displayName(): string
            {
                return $this->real->displayName();
            }

            public function settlementSource(): string
            {
                return $this->real->settlementSource();
            }

            public function webhookActsOnPaidOnly(): bool
            {
                return true;
            }

            public function reportsExpiry(): bool
            {
                return true;
            }

            public function webhookDisablesAfterFailures(): bool
            {
                return true;
            }

            public function feeRounding(): FeeRounding
            {
                return $this->real->feeRounding();
            }

            public function acknowledge(Request $request, JsonResponse $answer): Response
            {
                return $this->real->acknowledge($request, $answer);
            }

            public function fields(): array
            {
                return $this->real->fields();
            }

            public function probe(array $apiConfig): array
            {
                return $this->real->probe($apiConfig);
            }

            public function resolve(?array $apiConfig = null): array
            {
                return $this->real->resolve($apiConfig);
            }
        });
    }
}
