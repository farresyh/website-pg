<?php

namespace Tests\Feature\Services\Payment;

use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Supplier;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentEventRouter;
use App\Services\Payment\PaymentWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * ADR-022 2026-12-04 addendum, decisions 12 and 13: events are routed by
 * (gateway, our reference); one gateway never pays another's record; the
 * gateway's payment id is a consistency check, never the only key.
 */
class PaymentEventRouterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function order(array $overrides = []): Order
    {
        $supplier = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR']);

        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-ROUTER-1',
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'supplier_id' => $supplier->id,
            'supplier_product_ref' => 'FFP5',
            'cost_price' => 900,
            'standard_selling_price' => 900,
            'selling_price' => 1000,
            'transaction_fee' => 100,
            'final_amount' => 1100,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Pending->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_gateway' => 'chip',
            'payment_ref' => 'pay-1',
        ], $overrides));
    }

    private function paid(string $reference, string $paymentId, int $amountSen = 1100): PaymentWebhookEvent
    {
        return new PaymentWebhookEvent('paid', $reference, $paymentId, PaymentStatus::Paid, Charge::myr($amountSen));
    }

    private function route(string $gateway, PaymentWebhookEvent $event): int
    {
        return app(PaymentEventRouter::class)->route($gateway, $event)->getStatusCode();
    }

    public function test_pays_the_order_matched_by_gateway_reference_and_payment_id(): void
    {
        $order = $this->order();

        $this->assertSame(200, $this->route('chip', $this->paid('PG-ROUTER-1', 'pay-1')));
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_one_gateway_never_pays_another_gateways_order(): void
    {
        $order = $this->order(['payment_gateway' => 'hitpay']);

        $this->assertSame(404, $this->route('chip', $this->paid('PG-ROUTER-1', 'pay-1')));
        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    public function test_a_payment_id_naming_another_purchase_is_not_matched(): void
    {
        $order = $this->order();

        $this->assertSame(404, $this->route('chip', $this->paid('PG-ROUTER-1', 'pay-other')));
        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    public function test_an_order_whose_link_never_committed_is_not_matched(): void
    {
        $order = $this->order(['payment_ref' => null]);

        $this->assertSame(404, $this->route('chip', $this->paid('PG-ROUTER-1', '')));
        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    /** Decision 12, live test 5: a charge can arrive with a blank payment id. */
    public function test_a_blank_payment_id_matches_on_our_reference(): void
    {
        $order = $this->order(['payment_gateway' => 'hitpay']);

        $this->assertSame(200, $this->route('hitpay', $this->paid('PG-ROUTER-1', '')));
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_one_gateway_never_pays_another_gateways_membership_attempt(): void
    {
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'm@example.com',
            'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen,
            'total_charged_sen' => $plan->fee_sen + 100,
            'channel_code' => 'tng_a',
            'gateway' => 'hitpay',
            'subscription_number' => 'MS-ROUTER-1',
            'idempotency_key' => 'idem-router',
            'payment_ref' => 'pay-ms',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);

        $this->assertSame(404, $this->route('chip', $this->paid('MS-ROUTER-1', 'pay-ms', $attempt->total_charged_sen)));
        $this->assertSame(MembershipCheckoutAttemptStatus::Pending, $attempt->fresh()->status);
    }
}
