<?php

namespace Tests\Feature\Services\Payment;

use App\Models\Order;
use App\Models\PaymentGateway as PaymentGatewayRecord;
use App\Models\Supplier;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\WebhookSilence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** ADR-022 2026-12-11 Curlec addendum, decision 15. */
class WebhookSilenceTest extends TestCase
{
    use RefreshDatabase;

    // 2026-12-12 09:00 KL: "yesterday" is the Malaysia day 2026-12-11 = 2026-12-10 16:00 → 2026-12-11 16:00 UTC.
    private function now(): Carbon
    {
        return Carbon::parse('2026-12-12 01:00:00', 'UTC');
    }

    private function paidOrder(string $gateway, string $paidAtUtc, bool $test = false): void
    {
        static $n = 0;
        $n++;
        Order::query()->create(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => "PG-SIL{$n}",
            'customer_email' => 'buyer@example.com',
            'player_id' => '1',
            'supplier_id' => Supplier::query()->firstOrCreate(['slug' => 'gamevion'], ['name' => 'Gamevion', 'api_config' => [], 'currency' => 'MYR'])->id,
            'supplier_product_ref' => 'X',
            'cost_price' => 900, 'standard_selling_price' => 900, 'selling_price' => 1000, 'transaction_fee' => 0, 'final_amount' => 1000,
            'platform_profit' => 100, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_gateway' => $gateway, 'payment_ref' => "ref-{$n}", 'paid_at' => $paidAtUtc, 'is_test' => $test,
        ]);
    }

    public function test_a_gateway_paid_yesterday_with_no_paid_webhook_that_day_is_silent(): void
    {
        $this->paidOrder('hitpay', '2026-12-11 03:00:00');
        PaymentGatewayRecord::query()->create(['gateway_key' => 'hitpay', 'api_config' => [], 'last_paid_webhook_at' => '2026-12-10 15:59:00']);

        $lines = app(WebhookSilence::class)->lines($this->now());

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('HitPay: 1 order(s) paid on 2026-12-11', $lines[0]);
    }

    public function test_a_paid_webhook_that_day_is_not_silent(): void
    {
        $this->paidOrder('hitpay', '2026-12-11 03:00:00');
        PaymentGatewayRecord::query()->create(['gateway_key' => 'hitpay', 'api_config' => [], 'last_paid_webhook_at' => '2026-12-10 16:00:00']);

        $this->assertSame([], app(WebhookSilence::class)->lines($this->now()));
    }

    public function test_no_payment_yesterday_is_not_silent_and_test_orders_do_not_count(): void
    {
        $this->paidOrder('chip', '2026-12-10 15:00:00');          // the day before yesterday (KL)
        $this->paidOrder('chip', '2026-12-11 03:00:00', test: true);

        $this->assertSame([], app(WebhookSilence::class)->lines($this->now()));
    }

    public function test_a_gateway_that_never_had_a_paid_webhook_is_silent(): void
    {
        $this->paidOrder('chip', '2026-12-11 15:59:59');

        $this->assertStringStartsWith('CHIP: 1 order(s)', app(WebhookSilence::class)->lines($this->now())[0]);
    }
}
