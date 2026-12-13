<?php

namespace Tests\Feature\Services\Notification;

use App\Jobs\ResolveCheckoutContactJob;
use App\Models\AdminUser;
use App\Models\AffiliateBranding;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\Reseller;
use App\Models\WhatsappContact;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ReadsCustomerPhone;
use Tests\TestCase;

/**
 * ADR-116 second 2026-11-26 addendum: a message naming an order opts in that
 * order's checkout number (B), even when another number (A) sent it, once
 * OpenWA knows B on WhatsApp; a panel switch is the brake.
 */
class CustomerWhatsAppCheckoutOptInTest extends TestCase
{
    use ReadsCustomerPhone;
    use RefreshDatabase;

    private const CHECKOUT = '60123456789';   // B, typed at checkout as 0123456789

    private const CHECKOUT_LID = '234767895240796@lid';

    private const SENDER = '60199990000';     // A, a visible sender

    private const SENDER_LID = '888000111@lid';

    private const LOOKUP = 'http://openwa.test/api/sessions/cs-session/contacts/60123456789/lid';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openwa.base_url' => 'http://openwa.test',
            'services.openwa.webhook_secret' => 'test-secret',
            'services.openwa.session_id' => 'bot-session',
            'services.openwa.cs_session_id' => 'cs-session',
            'services.openwa.cs_api_key' => 'cs-key',
        ]);
        AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true]);
        Queue::fake();
    }

    private function order(array $overrides = []): Order
    {
        return Order::query()->create(self::readPhone(array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-'.Str::upper(Str::random(10)),
            'customer_email' => 'buyer@example.com',
            'customer_name' => 'Aina',
            'customer_phone' => '0123456789',
            'player_id' => '51049607',
            'payment_method' => 'fpx',
            'cost_price' => 900,
            'standard_selling_price' => 900,
            'selling_price' => 1000,
            'transaction_fee' => 90,
            'final_amount' => 1090,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::Failed->value,
            'supplier_id' => null,
        ], $overrides)));
    }

    private function inbound(string $body, string $from): void
    {
        $payload = json_encode([
            'event' => 'message.received',
            'sessionId' => 'cs-session',
            'data' => ['from' => $from, 'kind' => 'individual', 'body' => $body, 'id' => (string) Str::uuid(), 'fromMe' => false],
        ]);

        $this->call('POST', '/api/webhooks/openwa', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_OPENWA_SIGNATURE' => 'sha256='.hash_hmac('sha256', $payload, 'test-secret'),
        ], $payload)->assertOk();
    }

    private function lookupAnswers(?string $lid): void
    {
        Http::fake([self::LOOKUP => Http::response(['number' => self::CHECKOUT, 'lid' => $lid])]);
    }

    private function resolve(Order $order, ?string $senderChat = null): void
    {
        app()->call([new ResolveCheckoutContactJob($order->id, $senderChat), 'handle']);
    }

    /** A visible sender A asks about B's order, and OpenWA knows B. */
    private function askedBySender(Order $order): void
    {
        $this->inbound("order {$order->order_number}", self::SENDER.'@c.us');
        $this->lookupAnswers(self::CHECKOUT_LID);
        $this->resolve($order);
    }

    private function deliver(Order $order): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $order->refresh()->update(['delivery_status' => DeliveryStatus::NeedsReview->value]);
        $this->postJson("/api/orders/{$order->id}/mark-delivered", ['supplier_ref' => 'X1', 'supplier_price' => 4.75, 'note' => 'resent'])->assertOk();
    }

    /** @return Collection<int, CustomerNotification> */
    private function receipts(Order $order)
    {
        return CustomerNotification::query()->where('order_id', $order->id)->where('event', 'delivered_receipt')->orderBy('id')->get();
    }

    private function checkoutContact(): ?WhatsappContact
    {
        return WhatsappContact::query()->where('phone', self::CHECKOUT)->first();
    }

    public function test_the_source_fits_its_column(): void
    {
        // whatsapp_contacts.opt_in_source is varchar(20); sqlite would not complain.
        $this->assertLessThanOrEqual(20, strlen(WhatsappContact::SOURCE_ASKED_ORDER));
    }

    public function test_another_number_naming_an_order_queues_the_checkout_lookup(): void
    {
        $order = $this->order();

        $this->inbound("order {$order->order_number}", self::SENDER.'@c.us');

        Queue::assertPushedOn('whatsapp-lookup', ResolveCheckoutContactJob::class, fn ($job) => $job->orderId === $order->id && $job->senderChat === null);
    }

    public function test_no_lookup_when_the_sender_is_the_checkout_number_or_the_order_is_out_of_scope(): void
    {
        $this->inbound("order {$this->order()->order_number}", self::CHECKOUT.'@c.us');
        $this->inbound("order {$this->order(['is_test' => true])->order_number}", self::SENDER.'@c.us');
        $this->inbound("order {$this->order(['wallet_reseller_id' => Reseller::query()->create(['business_name' => 'Acme', 'is_active' => true])->id])->order_number}", self::SENDER.'@c.us');

        Queue::assertNotPushed(ResolveCheckoutContactJob::class);
    }

    public function test_no_lookup_when_the_checkout_number_is_already_known(): void
    {
        WhatsappContact::query()->create(['phone' => self::CHECKOUT, 'opted_in_at' => now(), 'opt_in_source' => 'message', 'opted_out_at' => now()]);

        $this->inbound("order {$this->order()->order_number}", self::SENDER.'@c.us');

        Queue::assertNotPushed(ResolveCheckoutContactJob::class);
    }

    public function test_the_checkout_number_is_opted_in_with_its_chat_and_the_asked_order(): void
    {
        $order = $this->order();

        $this->askedBySender($order);

        $contact = $this->checkoutContact();
        $this->assertSame([self::CHECKOUT_LID, WhatsappContact::SOURCE_ASKED_ORDER, $order->id, null],
            [$contact->chat_id, $contact->opt_in_source, $contact->opt_in_order_id, $contact->opted_out_at]);
        $this->assertSame('message', WhatsappContact::query()->where('phone', self::SENDER)->value('opt_in_source'));
    }

    public function test_a_number_whatsapp_does_not_know_is_left_alone(): void
    {
        $order = $this->order();
        $this->inbound("order {$order->order_number}", self::SENDER.'@c.us');
        $this->lookupAnswers(null);

        $this->resolve($order);

        $this->assertNull($this->checkoutContact());
    }

    public function test_a_later_order_gets_its_receipt_with_the_explanation_once(): void
    {
        $asked = $this->order();
        $this->askedBySender($asked);

        $first = $this->order();
        $this->deliver($first);
        $second = $this->order();
        $this->deliver($second);

        $firstReceipt = $this->receipts($first)->sole();
        $this->assertSame(self::CHECKOUT, $firstReceipt->phone);
        $this->assertStringContainsString("You're getting this receipt because order {$asked->order_number} was sent to our support chat. Reply STOP to stop all messages from us.", $firstReceipt->message);
        $this->assertSame(1, substr_count($firstReceipt->message, 'Reply STOP'));

        $secondReceipt = $this->receipts($second)->sole();
        $this->assertStringNotContainsString("You're getting this receipt", $secondReceipt->message);
        $this->assertStringEndsWith("\n\nReply STOP to stop all messages from us.", $secondReceipt->message);
        $this->assertNotNull($this->checkoutContact()->explained_at);
    }

    public function test_the_asked_order_reaches_both_the_checkout_number_and_the_sender(): void
    {
        $order = $this->order(['delivery_status' => DeliveryStatus::Pending->value]);
        $this->askedBySender($order);

        $this->deliver($order);

        $this->assertEqualsCanonicalizing([self::CHECKOUT, self::SENDER], $this->receipts($order)->pluck('phone')->all());
    }

    public function test_one_person_known_by_phone_and_chat_gets_one_receipt(): void
    {
        $order = $this->order(['delivery_status' => DeliveryStatus::Pending->value]);
        // B asks from its own hidden chat; the lookup proves the chat is B, so they are tied.
        $this->inbound("order {$order->order_number}", self::CHECKOUT_LID);
        $this->lookupAnswers(self::CHECKOUT_LID);
        $this->resolve($order, self::CHECKOUT_LID);

        $this->deliver($order);

        $this->assertSame([self::CHECKOUT], $this->receipts($order)->pluck('phone')->all());
        $this->assertSame('message', $this->checkoutContact()->opt_in_source);
    }

    public function test_a_hidden_chat_is_told_apart_from_the_checkout_number_only_once_its_chat_is_known(): void
    {
        WhatsappContact::query()->create(['phone' => self::CHECKOUT, 'opted_in_at' => now(), 'opt_in_source' => 'message']);

        // Lookup not run yet: the hidden chat may be B on another phone, so only B.
        $before = $this->order(['delivery_status' => DeliveryStatus::Pending->value]);
        $this->inbound("order {$before->order_number}", self::SENDER_LID);
        $this->deliver($before);
        $this->assertSame([self::CHECKOUT], $this->receipts($before)->pluck('phone')->all());

        // The lookup gives B another chat, so the hidden sender is someone else.
        $this->lookupAnswers(self::CHECKOUT_LID);
        $this->resolve($before, self::SENDER_LID);
        $after = $this->order(['delivery_status' => DeliveryStatus::Pending->value]);
        $this->inbound("order {$after->order_number}", self::SENDER_LID);
        $this->deliver($after);
        $this->assertEqualsCanonicalizing([self::CHECKOUT, self::SENDER_LID], $this->receipts($after)->map(fn ($r) => $r->phone ?? $r->chat_id)->all());
    }

    public function test_a_stop_is_never_undone_by_someone_else_even_from_a_hidden_chat(): void
    {
        // B said STOP from its hidden chat, never tied to its phone until now.
        WhatsappContact::query()->create(['chat_id' => self::CHECKOUT_LID, 'opted_in_at' => now()->subDay(), 'opt_in_source' => 'message', 'opted_out_at' => now()]);
        $asked = $this->order();

        $this->askedBySender($asked);
        $later = $this->order();
        $this->deliver($later);

        $contact = WhatsappContact::query()->where('chat_id', self::CHECKOUT_LID)->sole();
        $this->assertSame([self::CHECKOUT, 'message'], [$contact->phone, $contact->opt_in_source]);
        $this->assertNotNull($contact->opted_out_at);
        $this->assertCount(0, $this->receipts($later));
    }

    public function test_the_checkout_number_writing_to_us_makes_it_an_ordinary_opt_in(): void
    {
        $this->askedBySender($this->order());

        $this->inbound('hi, nak tanya', self::CHECKOUT_LID);

        $this->assertSame('message', $this->checkoutContact()->opt_in_source);
    }

    public function test_switching_off_stops_new_opt_ins_and_receipts_to_numbers_that_never_wrote_and_on_restores_them(): void
    {
        $this->askedBySender($this->order());
        PlatformSettings::current()->update(['opt_in_checkout_on_order_message' => false]);

        $later = $this->order();
        $this->deliver($later);
        $this->assertCount(0, $this->receipts($later));

        WhatsappContact::query()->delete();
        $this->askedBySender($this->order());
        $this->assertNull($this->checkoutContact());

        PlatformSettings::current()->update(['opt_in_checkout_on_order_message' => true]);
        $this->askedBySender($this->order());
        $again = $this->order();
        $this->deliver($again);
        $this->assertSame([self::CHECKOUT], $this->receipts($again)->pluck('phone')->all());
    }

    public function test_switching_off_still_ties_a_hidden_chat_proven_to_be_the_checkout_number(): void
    {
        PlatformSettings::current()->update(['opt_in_checkout_on_order_message' => false]);
        $order = $this->order();
        $this->inbound("order {$order->order_number}", self::CHECKOUT_LID);
        $this->lookupAnswers(self::CHECKOUT_LID);

        $this->resolve($order, self::CHECKOUT_LID);

        $this->assertSame([self::CHECKOUT_LID, 'message'], [$this->checkoutContact()->chat_id, $this->checkoutContact()->opt_in_source]);
    }

    public function test_a_hidden_sender_that_is_not_the_checkout_number_opts_the_checkout_number_in(): void
    {
        $order = $this->order();
        $this->inbound("order {$order->order_number}", self::SENDER_LID);
        $this->lookupAnswers(self::CHECKOUT_LID);

        $this->resolve($order, self::SENDER_LID);

        $this->assertSame(WhatsappContact::SOURCE_ASKED_ORDER, $this->checkoutContact()->opt_in_source);
        $this->assertNull(WhatsappContact::query()->where('chat_id', self::SENDER_LID)->value('phone'));
    }

    public function test_resolving_twice_changes_nothing_more(): void
    {
        $order = $this->order();
        $this->askedBySender($order);

        $this->resolve($order);

        $this->assertSame(2, WhatsappContact::query()->count());
    }

    public function test_the_switch_defaults_on_and_is_saved_from_platform_settings(): void
    {
        $this->assertTrue(PlatformSettings::current()->opt_in_checkout_on_order_message);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson('/api/settings/platform', [
            'maintenance_mode' => false,
            'vip_spend_threshold_sen' => 500000,
            'opt_in_checkout_on_order_message' => false,
        ])->assertOk()->assertJsonPath('opt_in_checkout_on_order_message', false);

        $this->assertFalse(PlatformSettings::current()->opt_in_checkout_on_order_message);
    }
}
