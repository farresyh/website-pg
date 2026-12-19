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
use Tests\Feature\Services\Payment\Fiuu\FiuuGatewayTest;
use Tests\TestCase;

/** ADR-022 2026-12-19 Fiuu addendum, decisions 10 and 13–15: form-encoded, through the shared controller and router. */
class FiuuWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: string}> */
    private array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.fiuu.merchant_id' => 'pekangame', 'services.fiuu.verify_key' => 'verify-1', 'services.fiuu.secret_key' => 'secret-1']);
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
            'order_number' => 'PG-ABC123',
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'supplier_id' => Supplier::query()->firstOrCreate(['slug' => 'gamevion'], ['name' => 'Gamevion', 'api_config' => [], 'currency' => 'MYR'])->id,
            'supplier_product_ref' => 'FFP5',
            'cost_price' => 100, 'standard_selling_price' => 100, 'selling_price' => 108, 'transaction_fee' => 2, 'final_amount' => 110,
            'platform_profit' => 8, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Pending->value, 'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_gateway' => 'fiuu', 'payment_ref' => 'PG-ABC123',
        ]);
    }

    /** Posted the way Fiuu posts: `application/x-www-form-urlencoded`. */
    private function deliver(array $overrides = [], string $secret = 'secret-1'): TestResponse
    {
        return $this->post('/api/webhooks/fiuu', FiuuGatewayTest::notification($overrides, $secret));
    }

    public function test_a_paid_notification_pays_its_order_and_keeps_its_transaction(): void
    {
        $order = $this->order();

        $this->deliver()->assertOk()->assertJson(['message' => 'ok']);

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('4280942317', $order->payment_transaction_id);
        $this->assertNull($order->gateway_fee_sen);
        Queue::assertPushed(FulfillOrderJob::class);
        $this->assertSame([], $this->alerts);
    }

    public function test_a_real_notification_in_rm_pays_its_order_without_an_alert(): void
    {
        $order = $this->order();

        $this->deliver(['currency' => 'RM'])->assertOk()->assertJson(['message' => 'ok']);

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame([], $this->alerts);
    }

    public function test_the_callback_is_answered_with_fiuus_token(): void
    {
        $this->order();

        $this->deliver(['nbcb' => '1'])->assertOk()->assertSeeText('CBTOKEN:MPSTATOK', false);
        // The notification and the callback of one transaction are one payment: no alert.
        $this->deliver(['nbcb' => '1'])->assertSeeText('CBTOKEN:MPSTATOK', false);
        $this->assertSame([], $this->alerts);
    }

    public function test_a_second_paid_transaction_for_the_same_order_is_alerted_never_delivered_twice(): void
    {
        $this->order();

        $this->deliver()->assertOk();
        $this->deliver(['tranID' => '4280942999'])->assertOk()->assertJson(['message' => 'already processed']);

        Queue::assertPushed(FulfillOrderJob::class, 1);
        $this->assertCount(1, $this->alerts);
        $this->assertSame('Paid twice', $this->alerts[0][0]);
        $this->assertStringContainsString('4280942999', $this->alerts[0][1]);
        $this->assertStringContainsString('Fiuu', $this->alerts[0][1]);
    }

    public function test_a_changed_amount_never_delivers(): void
    {
        $order = $this->order();

        // Signed by Fiuu for RM0.10: a real Fiuu payment of the wrong amount. Acknowledged and alerted, never delivered.
        $this->deliver(['amount' => '0.10'])->assertOk();

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
        Queue::assertNotPushed(FulfillOrderJob::class);
        $this->assertSame('Payment webhook not applied', $this->alerts[0][0]);
    }

    public function test_a_bad_skey_is_refused_and_a_failed_one_ignored(): void
    {
        $order = $this->order();

        $this->deliver([], 'not-the-secret')->assertUnauthorized();
        $this->deliver(['status' => '11'])->assertOk()->assertJson(['message' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
        $this->assertSame([], $this->alerts);
    }
}
