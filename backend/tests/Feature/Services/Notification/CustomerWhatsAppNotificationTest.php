<?php

namespace Tests\Feature\Services\Notification;

use App\Jobs\SendCustomerWhatsAppJob;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateDomain;
use App\Models\CustomerNotification;
use App\Models\Game;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Models\WhatsappContact;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\OrderStatusCard;
use App\Services\Notification\WhatsAppRecipient;
use App\Services\OpenWa\OpenWaRecipientNotOnWhatsAppException;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\ReadsCustomerPhone;
use Tests\TestCase;

/**
 * ADR-116 PR-B1: voucher codes reach the customer on WhatsApp.
 */
class CustomerWhatsAppNotificationTest extends TestCase
{
    use ReadsCustomerPhone;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marketingVoucherEnvelope();

        config([
            'services.openwa.base_url' => 'http://openwa.test',
            'services.openwa.cs_session_id' => 'cs-session',
            'services.openwa.cs_api_key' => 'cs-key',
            'services.openwa.notification_gap_min_seconds' => 10,
            'services.openwa.notification_gap_max_seconds' => 30,
        ]);
        // The platform brand's store name, as on production; without it the name falls back to business_name.
        AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true]);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
    }

    private function failedOrder(array $overrides = []): Order
    {
        return Order::query()->create(self::readPhone(array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-TEST'.Str::upper(Str::random(5)),
            'customer_email' => 'buyer@example.com',
            'customer_name' => 'Aina Sofea',
            'customer_phone' => '012-345 6789',
            'player_id' => '123456',
            'cost_price' => 900,
            'standard_selling_price' => 900,
            'selling_price' => 1000,
            'transaction_fee' => 90,
            'final_amount' => 1090,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::Failed->value,
        ], $overrides)));
    }

    public function test_issuing_a_voucher_for_a_failed_order_queues_the_code_on_whatsapp(): void
    {
        Queue::fake();
        $order = $this->failedOrder();

        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated();

        $voucher = Voucher::query()->sole();
        $notification = CustomerNotification::query()->sole();
        $this->assertSame('voucher_issued', $notification->event);
        $this->assertSame('queued', $notification->status);
        $this->assertSame('60123456789', $notification->phone); // normalised, not the raw input
        $this->assertSame($order->id, $notification->order_id);
        $this->assertStringContainsString($voucher->code, $notification->message);
        $this->assertStringContainsString('RM10.00', $notification->message);
        $this->assertStringContainsString('Hi Aina', $notification->message);
        $this->assertStringContainsString('*PekanGame*', $notification->message);
        Queue::assertPushedOn('whatsapp', SendCustomerWhatsAppJob::class);
    }

    /** ADR-094 decision 39 — a partial delivery's voucher says part of the order went through, never "combo". */
    public function test_a_partial_delivery_voucher_message_says_part_of_the_order_was_completed(): void
    {
        Queue::fake();
        $order = $this->failedOrder(['delivery_status' => DeliveryStatus::PartiallyDelivered->value]);
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb-partial-msg']);
        $component = Package::query()->create(['game_id' => $game->id, 'name' => 'C', 'denomination' => 1, 'cost_price' => 300, 'standard_selling_price' => 400, 'supplier_id' => $supplier->id, 'supplier_package_ref' => 'C']);
        foreach ([[1, DeliveryStatus::Delivered, 600], [2, DeliveryStatus::Failed, 400]] as [$n, $status, $price]) {
            OrderDeliveryLeg::query()->create(['order_id' => $order->id, 'component_package_id' => $component->id, 'supplier_id' => $supplier->id, 'leg_number' => $n, 'status' => $status->value, 'selling_price_sen' => $price]);
        }

        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated();

        $message = CustomerNotification::query()->sole()->message;
        $this->assertStringContainsString('part of your order', $message);
        $this->assertStringContainsString('RM4.00', $message); // 1000 cash × 400/1000
        $this->assertStringNotContainsStringIgnoringCase('combo', $message);
    }

    public function test_the_status_card_for_a_partial_delivery_is_a_final_answer(): void
    {
        $order = $this->failedOrder(['delivery_status' => DeliveryStatus::PartiallyDelivered->value]);

        $card = OrderStatusCard::render($order, ['name' => 'PekanGame', 'host' => 'pekangame.space', 'origin' => 'https://pekangame.space']);

        $this->assertStringContainsString('Partly delivered', $card);
        $this->assertStringNotContainsString('Processing', $card);
        $this->assertStringNotContainsStringIgnoringCase('combo', $card);
    }

    public function test_the_message_speaks_as_the_order_brand_and_links_its_own_domain(): void
    {
        Queue::fake();
        $brand = Affiliate::query()->create(['business_name' => 'FixFast', 'is_primary' => false, 'status' => 'active', 'markup_pct' => 0]);
        AffiliateBranding::query()->create(['affiliate_id' => $brand->id, 'store_name' => 'FixFast']);
        AffiliateDomain::query()->create(['affiliate_id' => $brand->id, 'hostname' => 'fixfastapp.com', 'status' => AffiliateDomainStatus::Active]);
        $order = $this->failedOrder(['affiliate_id' => $brand->id]);

        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated();

        $message = CustomerNotification::query()->sole()->message;
        $this->assertStringContainsString('*FixFast*', $message);
        $this->assertStringContainsString('fixfastapp.com', $message);
        $this->assertStringNotContainsString('PekanGame', $message);
    }

    public function test_with_the_switch_off_nothing_is_sent_but_the_admin_sees_why(): void
    {
        Queue::fake();
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => false]);
        $order = $this->failedOrder();

        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated();

        $notification = CustomerNotification::query()->sole();
        $this->assertSame('skipped', $notification->status);
        $this->assertSame('WhatsApp notifications are switched off', $notification->error);
        Queue::assertNothingPushed();
    }

    public function test_an_unusable_phone_is_skipped_not_sent(): void
    {
        Queue::fake();
        $order = $this->failedOrder(['customer_phone' => '12']);

        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated();

        $this->assertSame('skipped', CustomerNotification::query()->sole()->status);
        Queue::assertNothingPushed();
    }

    /** Item 229: a foreign voucher spends only on its own region's store, so the message names that store. */
    public function test_a_foreign_voucher_message_names_the_store_of_its_region(): void
    {
        Queue::fake();
        config(['services.storefront.url' => 'https://pekangame.com']);
        $order = $this->failedOrder(['currency' => 'PHP', 'region' => 'PH']);
        $voucher = Voucher::query()->create([
            'order_id' => $order->id,
            'affiliate_id' => $order->affiliate_id,
            'code' => 'VC-PH-STORE',
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'currency' => 'PHP',
            'amount' => 1000,
            'remaining' => 1000,
            'charge_amount_minor' => 13500,
            'charge_remaining_minor' => 13500,
            'status' => 'active',
            'reason' => 'test',
        ]);

        app(CustomerNotificationService::class)->voucherIssued($voucher);

        $message = CustomerNotification::query()->sole()->message;
        $this->assertStringContainsString('Use it at checkout on pekangame.com/ph with the same email', $message);
        $this->assertStringContainsString('₱135.00', $message);
    }

    public function test_a_test_order_never_messages_anyone(): void
    {
        Queue::fake();
        $order = $this->failedOrder(['is_test' => true]);
        $voucher = Voucher::query()->create([
            'order_id' => $order->id,
            'affiliate_id' => $order->affiliate_id,
            'code' => 'VC-SANDBOX',
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'amount' => 1000,
            'remaining' => 1000,
            'status' => 'active',
            'reason' => 'test',
        ]);

        app(CustomerNotificationService::class)->voucherIssued($voucher);
        app(CustomerNotificationService::class)->voucherRestored($order);

        $this->assertSame(0, CustomerNotification::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_restore_only_order_tells_the_customer_their_voucher_balance_is_back(): void
    {
        Queue::fake();
        $original = Voucher::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'code' => 'PG-FULLCOVER',
            'customer_email' => 'buyer@example.com',
            'amount' => 1000,
            'remaining' => 0,
            'status' => 'exhausted',
            'reason' => 'earlier compensation',
        ]);
        $order = $this->failedOrder(['voucher_id' => $original->id, 'voucher_discount' => 1000, 'transaction_fee' => 0, 'final_amount' => 0]);
        VoucherRedemption::query()->create(['voucher_id' => $original->id, 'order_id' => $order->id, 'amount' => 1000, 'status' => 'reserved']);

        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated()->assertJsonPath('restored_only', true);
        // A repeat click is idempotent on the voucher side, and must be on the message side too.
        $this->postJson("/api/orders/{$order->id}/voucher")->assertCreated();

        $notification = CustomerNotification::query()->sole();
        $this->assertSame('voucher_restored', $notification->event);
        $this->assertStringContainsString('PG-FULLCOVER', $notification->message);
        $this->assertStringContainsString('RM10.00', $notification->message);
        Queue::assertPushed(SendCustomerWhatsAppJob::class, 1);
    }

    /**
     * ADR-068 2026-11-29 addendum, decision 18: every branded message opens
     * with its brand, and the one STOP footer is only where it is true (a
     * voucher still goes after a STOP, so its message never offers STOP).
     */
    public function test_every_branded_message_opens_with_its_brand_and_only_opt_in_messages_offer_stop(): void
    {
        Queue::fake();
        $service = app(CustomerNotificationService::class);
        WhatsappContact::query()->create(['phone' => '60123456789', 'opted_in_at' => now(), 'opt_in_source' => 'message']);

        $failed = $this->failedOrder();
        $this->postJson("/api/orders/{$failed->id}/voucher")->assertCreated();
        $service->orderStatusCard($failed, WhatsAppRecipient::phone('60123456789'), 'm-1');
        $service->orderDelivered($this->failedOrder(['delivery_status' => DeliveryStatus::Delivered->value])->id);

        $rows = CustomerNotification::query()->get()->keyBy('event');
        $this->assertEqualsCanonicalizing(['voucher_issued', 'status_card', 'delivered_receipt'], $rows->keys()->all());
        foreach ($rows as $event => $row) {
            $this->assertStringStartsWith('*PekanGame*', $row->message, $event);
        }
        $this->assertStringEndsWith(CustomerNotificationService::STOP_FOOTER, $rows['delivered_receipt']->message);
        // The footer, not the word: a random order number can spell STOP (PG-TESTOPPHI did).
        $this->assertStringNotContainsString(CustomerNotificationService::STOP_FOOTER, $rows['voucher_issued']->message);
    }

    public function test_a_standalone_voucher_is_sent_only_when_the_admin_gave_a_phone(): void
    {
        Queue::fake();
        $base = ['expires_at' => '2030-01-01', 'customer_email' => 'fan@example.com', 'affiliate_id' => $this->primaryAffiliate()->id, 'amount' => 500, 'reason' => 'Promo'];

        $this->postJson('/api/vouchers', $base + ['idempotency_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(0, CustomerNotification::query()->count());

        $this->postJson('/api/vouchers', $base + ['customer_phone' => '+60 11-2233 4455', 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $notification = CustomerNotification::query()->sole();
        $this->assertSame('601122334455', $notification->phone);
        $this->assertNull($notification->order_id);
        $this->assertStringContainsString('Hi there', $notification->message);
    }

    public function test_back_to_back_notifications_are_spaced_out(): void
    {
        Queue::fake();
        $first = $this->failedOrder();
        $second = $this->failedOrder();

        $this->postJson("/api/orders/{$first->id}/voucher")->assertCreated();
        $this->postJson("/api/orders/{$second->id}/voucher")->assertCreated();

        $delays = [];
        Queue::assertPushed(SendCustomerWhatsAppJob::class, function (SendCustomerWhatsAppJob $job) use (&$delays) {
            $delays[] = $job->delay;

            return true;
        });
        $gap = $delays[1]->getTimestamp() - $delays[0]->getTimestamp();
        $this->assertGreaterThanOrEqual(10, $gap);
        $this->assertLessThanOrEqual(30, $gap);
    }

    private function queuedNotification(): CustomerNotification
    {
        return CustomerNotification::query()->create([
            'event' => 'voucher_issued',
            'dedupe_key' => 'voucher_issued:voucher:1',
            'phone' => '60123456789',
            'message' => 'hello',
            'status' => 'queued',
        ]);
    }

    public function test_the_job_sends_from_the_customer_support_session_and_marks_it_sent(): void
    {
        Http::fake(['openwa.test/*' => Http::response(['success' => true], 200)]);
        $notification = $this->queuedNotification();

        (new SendCustomerWhatsAppJob($notification->id))->handle();

        Http::assertSent(fn ($request) => $request->url() === 'http://openwa.test/api/sessions/cs-session/messages/send-text'
            && $request['chatId'] === '60123456789@c.us'
            && $request->hasHeader('Authorization', 'Bearer cs-key'));
        $notification->refresh();
        $this->assertSame('sent', $notification->status);
        $this->assertSame(1, $notification->attempts);
        $this->assertNotNull($notification->sent_at);
    }

    public function test_an_openwa_pacing_refusal_waits_instead_of_failing(): void
    {
        Http::fake(['openwa.test/*' => Http::response(['code' => 'SEND_PACING_LIMITED', 'retryAfterSeconds' => 1200], 429)]);
        $notification = $this->queuedNotification();
        $job = (new SendCustomerWhatsAppJob($notification->id))->withFakeQueueInteractions();

        $job->handle();

        $job->assertReleased(1200);
        $notification->refresh();
        $this->assertSame('queued', $notification->status);
        $this->assertSame(0, $notification->attempts);
    }

    public function test_a_real_failure_throws_for_retry_and_failed_marks_the_row(): void
    {
        Http::fake(['openwa.test/*' => Http::response(['error' => 'boom'], 500)]);
        $notification = $this->queuedNotification();
        $job = new SendCustomerWhatsAppJob($notification->id);

        try {
            $job->handle();
            $this->fail('Expected the send to throw.');
        } catch (RuntimeException) {
        }
        $job->failed(new RuntimeException('send-text failed with status 500'));

        $notification->refresh();
        $this->assertSame('failed', $notification->status);
        $this->assertStringContainsString('500', $notification->error);
    }

    /** PRD §16 item 96: a number that is not on WhatsApp fails at once, and the admin sees why. */
    public function test_a_number_not_on_whatsapp_fails_the_job_at_once(): void
    {
        Http::fake(['openwa.test/*' => Http::response(['message' => 'WhatsApp reports recipient 60123456789@s.whatsapp.net is not registered'], 400)]);
        $notification = $this->queuedNotification();
        $job = (new SendCustomerWhatsAppJob($notification->id))->withFakeQueueInteractions();

        try {
            (new Pipeline($this->app))->send($job)->through($job->middleware())->then(fn ($job) => $job->handle());
            $this->fail('Expected the send to throw.');
        } catch (OpenWaRecipientNotOnWhatsAppException $e) {
            $job->failed($e);
        }

        $job->assertFailed();
        $notification->refresh();
        $this->assertSame('failed', $notification->status);
        $this->assertStringContainsString('not on WhatsApp', $notification->error);
    }

    public function test_an_already_sent_row_is_never_sent_again(): void
    {
        Http::fake();
        $notification = $this->queuedNotification();
        $notification->update(['status' => 'sent']);

        (new SendCustomerWhatsAppJob($notification->id))->handle();

        Http::assertNothingSent();
    }
}
