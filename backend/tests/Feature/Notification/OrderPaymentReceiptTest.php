<?php

namespace Tests\Feature\Notification;

use App\Jobs\SendOrderPaymentReceiptJob;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\Order;
use App\Models\OrderPaymentReceipt;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Services\Notification\OrderPaymentReceiptMessage;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\OrderPaymentOutcome;
use App\Services\Payment\OrderPaymentOutcomeService;
use App\Support\BrandIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-116 2026-12-06 addendum (the order payment receipt) and its second
 * addendum (A: the mail API's 409, B: the row written with Paid and the sweep).
 */
class OrderPaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PlatformSettings::current()->update(['payment_receipt_email_enabled' => true, 'company_legal_name' => 'LWF Group Sdn. Bhd.', 'company_reg_no' => '202601038896', 'company_address' => 'Klang']);
        // The platform storefront on the sending domain, as on prod (ADR-116 2026-12-13 addendum).
        config(['services.openwa.cs_phone' => '+60 11-4301 3150', 'services.resend.api_key' => 'sk_test', 'services.storefront.url' => 'https://pekangame.com']);
    }

    private function order(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-'.strtoupper(uniqid()),
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'server_id' => '2011',
            'product_name' => '257 Diamonds',
            'cost_price' => 1800,
            'standard_selling_price' => 2100,
            'selling_price' => 1950,
            'promo_discount_sen' => 100,
            'voucher_discount' => 0,
            'transaction_fee' => 37,
            'final_amount' => 1987,
            'platform_profit' => 150,
            'affiliate_profit' => 0,
            'channel_code' => 'tng_a',
            'payment_method' => 'ewallet',
            'payment_ref' => 'pr-'.uniqid(),
            'payment_status' => PaymentStatus::Pending->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
        ], $overrides));
    }

    private function paid(Order $order): OrderPaymentOutcome
    {
        return app(OrderPaymentOutcomeService::class)->applyPaid($order, Charge::myr($order->final_amount));
    }

    public function test_a_gateway_paid_order_writes_one_queued_receipt_and_queues_it(): void
    {
        Queue::fake();
        $order = $this->order();

        $this->assertSame(OrderPaymentOutcome::Fulfilling, $this->paid($order));
        $this->assertSame(OrderPaymentOutcome::AlreadyProcessed, $this->paid($order));

        $receipt = OrderPaymentReceipt::query()->where('order_id', $order->id)->sole();
        $this->assertSame('queued', $receipt->status);
        $this->assertSame('buyer@example.com', $receipt->email);
        $this->assertFalse($receipt->after_failure);
        Queue::assertPushedOn('default', SendOrderPaymentReceiptJob::class, fn ($job) => $job->receiptId === $receipt->id);
        Queue::assertPushed(SendOrderPaymentReceiptJob::class, 1);
    }

    /** Decision 4: the money arrived after the order failed; the receipt still goes, amount only. */
    public function test_paid_after_a_failure_writes_an_amount_only_receipt(): void
    {
        Queue::fake();
        $order = $this->order(['payment_status' => PaymentStatus::Failed->value]);

        $this->assertSame(OrderPaymentOutcome::FlaggedForReview, $this->paid($order));

        $receipt = $order->paymentReceipt()->sole();
        $this->assertTrue($receipt->after_failure);
        $this->assertSame([], OrderPaymentReceiptMessage::amountLines($order->fresh(), true));
    }

    /** Decisions 3 and 16: no receipt while the switch is off, for a test order, a wallet order or no email. */
    public function test_no_receipt_outside_its_scope(): void
    {
        Queue::fake();
        $this->paid($this->order(['is_test' => true]));
        $this->paid($this->order(['customer_email' => '']));

        PlatformSettings::current()->update(['payment_receipt_email_enabled' => false]);
        $this->paid($this->order());

        $this->assertSame(0, OrderPaymentReceipt::query()->count());
        Queue::assertNotPushed(SendOrderPaymentReceiptJob::class);
    }

    /**
     * The receipt's sum test (decision 8): Price − Promo − Voucher + Fee is
     * always the total paid, so the promo never reads as taken twice.
     */
    public function test_the_receipt_lines_always_sum_to_the_total_paid(): void
    {
        $cases = [
            ['selling_price' => 1950, 'promo_discount_sen' => 100, 'voucher_discount' => 0, 'transaction_fee' => 37],
            ['selling_price' => 4500, 'promo_discount_sen' => 0, 'voucher_discount' => 4500, 'transaction_fee' => 0],
            ['selling_price' => 720, 'promo_discount_sen' => 80, 'voucher_discount' => 200, 'transaction_fee' => 100],
            ['selling_price' => 10000, 'promo_discount_sen' => 0, 'voucher_discount' => 0, 'transaction_fee' => 190],
        ];

        foreach ($cases as $case) {
            $order = new Order([...$case, 'final_amount' => $case['selling_price'] - $case['voucher_discount'] + $case['transaction_fee']]);
            $sum = array_sum(array_map(fn (array $line) => $line[1] ?? 0, OrderPaymentReceiptMessage::amountLines($order, false)));

            $this->assertSame($order->final_amount, $sum, json_encode($case));
        }
    }

    public function test_the_job_sends_the_receipt_in_the_brands_name_with_an_idempotency_key(): void
    {
        Http::fake(['*/emails' => Http::response(['success' => true], 200)]);
        PaymentMethod::query()->updateOrCreate(['channel_code' => 'tng_a'], ['method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'hitpay', 'is_active' => true]);
        $order = $this->order(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => '2026-12-06 13:42:00', 'member_discount_percent' => 70, 'normal_selling_price' => 2100]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

        $brand = BrandIdentity::of($order->affiliate_id)->name;

        SendOrderPaymentReceiptJob::dispatchSync($receipt->id);

        Http::assertSent(function ($request) use ($order, $brand) {
            $body = $request['html'];

            return $request['subject'] === "{$brand} — Payment receipt {$order->order_number} (RM19.87)"
                && str_starts_with($request['from'], "{$brand} <")
                && $request->hasHeader('Idempotency-Key', "order-payment-receipt:{$order->order_number}")
                && str_contains($body, '257 Diamonds')
                && str_contains($body, '6 Dec 2026, 9:42 PM (MYT)')
                && str_contains(html_entity_decode($body, ENT_QUOTES), "Touch 'n Go eWallet")
                // ADR-027 2026-12-07 addendum, decision 5: the saving, never the tier's cut of the markup (70%).
                && str_contains($body, 'Member price (you saved RM1.50)')
                && ! str_contains($body, '70%')
                && str_contains($body, '−RM1.00')
                && str_contains($body, "/order/status/{$order->order_number}")
                && str_contains($body, 'https://wa.me/601143013150?text=')
                && str_contains($body, 'LWF Group Sdn. Bhd. (202601038896)');
        });
        $this->assertSame('sent', $receipt->fresh()->status);
        $this->assertSame(1, $receipt->fresh()->attempts);
    }

    /** Second addendum, A: with an idempotency key, the mail API's 409 means it already accepted this receipt. */
    public function test_a_409_from_the_mail_api_counts_as_sent(): void
    {
        Http::fake(['*/emails' => Http::response(['error' => 'Idempotency key already used'], 409)]);
        $order = $this->order(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now()]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

        SendOrderPaymentReceiptJob::dispatchSync($receipt->id);

        $this->assertSame('sent', $receipt->fresh()->status);
    }

    public function test_a_receipt_that_gives_up_is_marked_failed_for_the_admin_page(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::Paid->value]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

        (new SendOrderPaymentReceiptJob($receipt->id))->failed(new RuntimeException('Email send failed: HTTP 503'));

        $this->assertSame('failed', $receipt->fresh()->status);
        $this->assertStringContainsString('HTTP 503', (string) $receipt->fresh()->error);
    }

    /** Decision 8 (Q25): a third-party brand's receipt names only the collector, and a voucher full cover says so (G). */
    public function test_a_third_party_brand_names_only_the_collector(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'PajoStore', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => false]);
        $order = $this->order(['affiliate_id' => $affiliate->id, 'payment_status' => PaymentStatus::Paid->value, 'selling_price' => 4500, 'promo_discount_sen' => 0, 'voucher_discount' => 4500, 'transaction_fee' => 0, 'final_amount' => 0]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

        $data = OrderPaymentReceiptMessage::build($receipt, ['storeName' => 'PajoStore', 'logoUrl' => null, 'storeUrl' => 'https://pajostore.com', 'links' => false])['data'];

        $this->assertNull($data['seller']);
        $this->assertSame('Payment collected by LWF Group Sdn. Bhd.', $data['collectorLine']);
        $this->assertSame('Voucher', $data['method']);
        $this->assertSame('Your voucher covered this order in full.', $data['opening']);
        $this->assertNull($data['trackUrl']);
    }

    /**
     * ADR-116 2026-12-12 addendum: a third-party brand's receipt goes out from our domain in the brand's name, so a
     * link to the brand's own domain is a brand/sender/link mismatch, the pattern behind the Plunk phishing flag.
     * It carries no link at all; an owned brand's receipt keeps its buttons.
     */
    public function test_a_third_party_brand_receipt_has_no_links_and_an_owned_one_keeps_them(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'PajoStore', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => false]);
        $third = $this->order(['affiliate_id' => $affiliate->id, 'payment_status' => PaymentStatus::Paid->value]);
        $owned = $this->order(['payment_status' => PaymentStatus::Paid->value]);
        $render = function (Order $order, array $branding): string {
            $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

            return app(Markdown::class)->render('emails.order-payment-receipt', OrderPaymentReceiptMessage::build($receipt, $branding)['data'])->toHtml();
        };

        $html = $render($third, ['storeName' => 'PajoStore', 'logoUrl' => 'https://cdn.example.test/5-email.png', 'storeUrl' => 'https://pajostore.com', 'links' => false]);

        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringContainsString($third->order_number, $html);
        $this->assertStringContainsString('PajoStore website', $html);
        $this->assertStringContainsString('alt="PajoStore"', $html);
        $this->assertStringContainsString('WhatsApp us at +60 11-4301 3150', $html);

        $html = $render($owned, ['storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => 'https://pekangame.com', 'links' => true]);

        $this->assertStringContainsString('href="https://pekangame.com/order/status/'.$owned->order_number.'"', $html);
        $this->assertStringContainsString('href="https://wa.me/601143013150?text=', $html);
        $this->assertStringContainsString('href="https://pekangame.com"', $html);
    }

    /** The player label is typed by the customer: Markdown in it must not become a link in the email. */
    public function test_markdown_in_the_player_label_stays_text(): void
    {
        $order = $this->order(['player_id' => '[click](https://evil.test)', 'server_id' => null, 'payment_status' => PaymentStatus::Paid->value]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

        $data = OrderPaymentReceiptMessage::build($receipt, ['storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => 'https://pekangame.com', 'links' => true])['data'];
        $html = app(Markdown::class)->render('emails.order-payment-receipt', $data)->toHtml();

        $this->assertStringNotContainsString('href="https://evil.test"', $html);
        $this->assertStringContainsString('[click](https://evil.test)', $html);
    }

    /** Second addendum, B: a receipt whose dispatch was lost is queued again; a recent or finished one is not. */
    public function test_the_sweep_requeues_only_a_stale_queued_receipt(): void
    {
        Queue::fake();
        $stale = OrderPaymentReceipt::query()->create(['order_id' => $this->order()->id, 'email' => 'a@example.com', 'status' => 'queued']);
        $recent = OrderPaymentReceipt::query()->create(['order_id' => $this->order()->id, 'email' => 'b@example.com', 'status' => 'queued']);
        $sent = OrderPaymentReceipt::query()->create(['order_id' => $this->order()->id, 'email' => 'c@example.com', 'status' => 'sent']);
        OrderPaymentReceipt::query()->whereKey([$stale->id, $sent->id])->update(['updated_at' => now()->subMinutes(31)]);

        $this->artisan('app:redispatch-order-payment-receipts')->assertSuccessful();

        Queue::assertPushed(SendOrderPaymentReceiptJob::class, 1);
        Queue::assertPushed(SendOrderPaymentReceiptJob::class, fn ($job) => $job->receiptId === $stale->id);
        $this->assertTrue($stale->fresh()->updated_at->gt(now()->subMinute()));
        $this->assertNotNull($recent);
    }

    /** Decision 12 (Q21): the admin order page shows the receipt's status; decision 16: the switch is saved from Settings. */
    public function test_the_admin_sees_the_receipt_and_saves_the_switch(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $order = $this->order(['payment_status' => PaymentStatus::Paid->value]);
        OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'failed', 'error' => 'HTTP 503']);

        $this->getJson("/api/orders/{$order->id}")->assertOk()
            ->assertJsonPath('payment_receipt.status', 'failed')
            ->assertJsonPath('payment_receipt.error', 'HTTP 503');
        $this->getJson('/api/orders/'.$this->order()->id)->assertOk()->assertJsonPath('payment_receipt', null);

        $this->putJson('/api/settings/platform', ['maintenance_mode' => false, 'vip_spend_threshold_sen' => 500000, 'payment_receipt_email_enabled' => false])
            ->assertOk()->assertJsonPath('payment_receipt_email_enabled', false);
        $this->assertFalse(PlatformSettings::current()->fresh()->payment_receipt_email_enabled);
    }
}
