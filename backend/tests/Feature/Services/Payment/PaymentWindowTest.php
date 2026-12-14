<?php

namespace Tests\Feature\Services\Payment;

use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentSurface;
use App\Services\Payment\PaymentWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-022 2026-12-14 second addendum: the payment window is set per method,
 * kept on the record, and ends a payment at a gateway that never reports
 * expiry (decisions 1–4, 9).
 */
class PaymentWindowTest extends TestCase
{
    use RefreshDatabase;

    /** A HitPay QR row as production has it (the 2026-12-14 migrations write rows only where methods exist). */
    public static function qrMethod(string $channelCode, string $currency, int $minutes, int $qrSeconds): PaymentMethod
    {
        return PaymentMethod::query()->create([
            'channel_code' => $channelCode, 'method_key' => explode('_', $channelCode)[0], 'label' => $channelCode,
            'category' => 'qr', 'gateway' => 'hitpay', 'currency' => $currency, 'is_active' => true,
            'percentage_rate' => 1, 'flat_fee_minor' => 0, 'min_order_minor' => 0,
            'offered_storefront' => true, 'offered_membership' => false, 'offered_reseller_topup' => false,
            'payable_minutes' => $minutes, 'qr_lifetime_seconds' => $qrSeconds,
        ]);
    }

    private function bindPending(string $gateway, array $data = []): void
    {
        $this->app->bind("payment-gateway.{$gateway}", fn () => new class($data) implements PaymentGateway
        {
            public function __construct(private readonly array $data) {}

            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                return PaymentResponse::success($this->data + ['status' => 'created', 'failure_is_final' => false], PaymentStatus::Pending);
            }

            public function cancelPayment(string $paymentRequestId): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function verifyWebhookSignature(Request $request): bool
            {
                return true;
            }

            public function parseWebhookEvent(array $payload): PaymentWebhookEvent
            {
                throw new RuntimeException('not used');
            }
        });
    }

    public function test_a_gateway_that_never_reports_expiry_is_ended_by_the_records_window(): void
    {
        $this->bindPending('curlec');
        $lookup = fn ($until) => app(PaymentGatewayFactory::class)->lookup('curlec', 'order_1', $until);

        $this->assertSame(PaymentStatus::Pending, $lookup(now()->addMinute())->status, 'inside the window');
        $this->assertSame(PaymentStatus::Pending, $lookup(null)->status, 'no window: never guessed');

        $past = $lookup(now()->subSecond());
        $this->assertSame(PaymentStatus::Failed, $past->status);
        $this->assertTrue($past->isFinalFailure());
        $this->assertTrue($past->endedByExpiry());
    }

    public function test_a_payment_in_progress_is_never_ended_by_the_window(): void
    {
        $this->bindPending('curlec', ['status' => 'authorized', 'in_progress' => true]);

        $answer = app(PaymentGatewayFactory::class)->lookup('curlec', 'order_1', now()->subHour());

        $this->assertSame(PaymentStatus::Pending, $answer->status);
    }

    public function test_a_gateway_that_reports_expiry_keeps_its_own_answer(): void
    {
        $this->bindPending('hitpay');

        $answer = app(PaymentGatewayFactory::class)->lookup('hitpay', 'req_1', now()->subHour());

        $this->assertSame(PaymentStatus::Pending, $answer->status);
    }

    public function test_the_window_comes_from_the_method_row_even_switched_off_else_the_config(): void
    {
        $this->freezeSecond();
        config(['services.payment.payable_minutes' => 30]);
        self::qrMethod('paynow_a', 'SGD', 10, 480);
        self::qrMethod('qrph_a', 'PHP', 6, 300)->update(['is_active' => false]);

        $this->assertEquals(now()->addMinutes(10), PaymentMethod::payableUntil('paynow_a'));
        $this->assertEquals(now()->addMinutes(6), PaymentMethod::payableUntil('qrph_a'));
        $this->assertEquals(now()->addMinutes(30), PaymentMethod::payableUntil('no_such_channel'));
    }

    public function test_a_qr_method_is_offered_only_on_the_storefront(): void
    {
        self::qrMethod('paynow_a', 'SGD', 10, 480)->update(['offered_membership' => true, 'offered_reseller_topup' => true]);

        $offered = fn (PaymentSurface $surface) => PaymentMethod::query()->offered($surface, 'SGD')->pluck('channel_code')->all();
        $chargeable = fn (PaymentSurface $surface) => PaymentMethod::query()->chargeableForChannel('paynow_a', $surface, 'SGD')->exists();

        $this->assertSame(['paynow_a'], $offered(PaymentSurface::Storefront));
        $this->assertSame([], $offered(PaymentSurface::Membership));
        $this->assertSame([], $offered(PaymentSurface::ResellerTopup));
        $this->assertTrue($chargeable(PaymentSurface::Storefront));
        $this->assertFalse($chargeable(PaymentSurface::Membership));
        $this->assertFalse($chargeable(PaymentSurface::ResellerTopup));
    }

    public function test_the_sweeps_select_by_the_records_window_and_still_find_an_old_row(): void
    {
        config(['services.payment.payable_minutes' => 30]);
        $due = $this->order(['payment_expires_at' => now()->subMinute()], createdMinutesAgo: 7);
        $open = $this->order(['payment_expires_at' => now()->addMinutes(5)], createdMinutesAgo: 45);
        $old = $this->order(['payment_expires_at' => null], createdMinutesAgo: 45);
        $young = $this->order(['payment_expires_at' => null], createdMinutesAgo: 10);

        $this->assertEqualsCanonicalizing([$due->id, $old->id], Order::query()->pastPaymentWindow()->pluck('id')->all());
        $this->assertNotContains($open->id, Order::query()->pastPaymentWindow()->pluck('id')->all());
        $this->assertNotContains($young->id, Order::query()->pastPaymentWindow()->pluck('id')->all());
        $this->assertSame(0, MembershipCheckoutAttempt::query()->pastPaymentWindow()->count());
    }

    public function test_the_sweep_fails_an_unpaid_order_at_its_window_and_leaves_an_open_one(): void
    {
        $this->bindPending('curlec');
        $due = $this->order(['payment_expires_at' => now()->subMinute()], createdMinutesAgo: 7);
        $open = $this->order(['payment_expires_at' => now()->addMinutes(5)], createdMinutesAgo: 45);

        $this->artisan('app:reconcile-pending-payments')->assertSuccessful();

        $this->assertSame(PaymentStatus::Failed, $due->fresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $open->fresh()->payment_status);
    }

    private function order(array $overrides, int $createdMinutesAgo): Order
    {
        $order = Order::query()->create(array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-'.uniqid(),
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'cost_price' => 900,
            'standard_selling_price' => 900,
            'selling_price' => 1000,
            'transaction_fee' => 0,
            'final_amount' => 1000,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Pending->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_gateway' => 'curlec',
            'payment_ref' => 'order_'.uniqid(),
        ], $overrides));
        $order->forceFill(['created_at' => now()->subMinutes($createdMinutesAgo)])->save();

        return $order;
    }
}
