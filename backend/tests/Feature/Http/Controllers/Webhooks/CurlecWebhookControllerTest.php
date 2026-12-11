<?php

namespace Tests\Feature\Http\Controllers\Webhooks;

use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Models\Supplier;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/** ADR-022 2026-12-11 Curlec addendum, decisions 13–14: through the shared controller and router. */
class CurlecWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: string}> */
    private array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.curlec.key_id' => 'rzp_live_1', 'services.curlec.key_secret' => 'secret-1', 'services.curlec.webhook_secret' => 'whsec-1']);
        Queue::fake();
        $alerter = Mockery::mock(BackupFailureAlerter::class);
        $alerter->shouldReceive('alert')->andReturnUsing(function (string $subject, string $body) {
            $this->alerts[] = [$subject, $body];
        });
        $this->app->instance(BackupFailureAlerter::class, $alerter);
    }

    private function order(): Order
    {
        return Order::query()->create(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-CURLEC1',
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'supplier_id' => Supplier::query()->firstOrCreate(['slug' => 'gamevion'], ['name' => 'Gamevion', 'api_config' => [], 'currency' => 'MYR'])->id,
            'supplier_product_ref' => 'FFP5',
            'cost_price' => 900, 'standard_selling_price' => 900, 'selling_price' => 1000, 'transaction_fee' => 16, 'final_amount' => 1016,
            'platform_profit' => 100, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Pending->value, 'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_gateway' => 'curlec', 'payment_ref' => 'order_1',
        ]);
    }

    private function deliver(array $payment, string $secret = 'whsec-1'): TestResponse
    {
        $body = json_encode(['entity' => 'event', 'event' => 'payment.captured', 'payload' => ['payment' => ['entity' => array_merge([
            'id' => 'pay_1', 'amount' => 1016, 'currency' => 'MYR', 'status' => 'captured', 'order_id' => 'order_1',
            'fee' => 16, 'tax' => 1, 'created_at' => 1796959830, 'notes' => ['reference' => 'PG-CURLEC1'],
        ], $payment)]]]);

        return $this->call('POST', '/api/webhooks/curlec', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret),
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_1',
        ], content: $body);
    }

    public function test_a_captured_payment_pays_its_order_with_curlecs_fee(): void
    {
        $order = $this->order();

        $this->deliver([])->assertOk();

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(16, $order->gateway_fee_sen);
        Queue::assertPushed(FulfillOrderJob::class);
        $this->assertSame([], $this->alerts);
    }

    public function test_an_unmatched_or_wrong_amount_event_is_acknowledged_and_alerted_so_curlec_never_disables_the_webhook(): void
    {
        $order = $this->order();

        $this->deliver(['order_id' => 'order_9', 'notes' => ['reference' => 'PG-NOPE']])->assertOk();
        $this->deliver(['amount' => 1])->assertOk();

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
        $this->assertCount(2, $this->alerts);
        $this->assertSame('Payment webhook not applied', $this->alerts[0][0]);
    }

    public function test_a_bad_signature_is_refused(): void
    {
        $this->order();

        $this->deliver([], 'secret-1')->assertUnauthorized();
        $this->assertSame([], $this->alerts);
    }
}
