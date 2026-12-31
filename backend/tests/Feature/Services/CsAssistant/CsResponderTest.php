<?php

namespace Tests\Feature\Services\CsAssistant;

use App\Console\Commands\CsAssistant\PruneCsMessagesCommand;
use App\Jobs\DraftCsReplyJob;
use App\Jobs\SendCustomerWhatsAppJob;
use App\Models\Affiliate;
use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsHandover;
use App\Models\CsIgnoredChat;
use App\Models\CsMessage;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Models\WhatsappContact;
use App\Models\WhatsAppGroup;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\CsAssistant\CsChatContext;
use App\Services\CsAssistant\CsResponder;
use App\Services\CsAssistant\Handover\CsHandovers;
use App\Services\Llm\ChatModel;
use App\Services\Llm\ChatModelException;
use App\Services\Llm\ChatModels;
use App\Services\Llm\ChatRequest;
use App\Services\Llm\ChatResponse;
use App\Services\Llm\FakeChatModel;
use App\Services\Notification\WhatsAppOutbox;
use App\Services\Notification\WhatsAppRecipient;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ADR-136: one decision per customer burst. Shadow keeps it and sends
 * nothing; Live sends the answer or hands the chat to staff.
 */
class CsResponderTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 'chat-a';

    private const PHONE = '60123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.storefront.url' => 'https://pekangame.com',
            'services.onboarding.url' => 'https://onboarding.pekangame.space',
            'services.anthropic.api_key' => 'test-key',
        ]);
        $this->primaryAffiliate();
        CsAssistantSettings::current()->update(['mode' => CsAssistantSettings::MODE_SHADOW]);
        $this->travelTo('2026-11-05 04:00:00');
    }

    private function msg(string $sender, ?string $body, string $at, array $extra = [], string $chat = self::CHAT): CsMessage
    {
        return CsMessage::query()->create($extra + [
            'wa_message_id' => Str::random(20),
            'chat_hash' => str_pad($chat, 64, '0'),
            'direction' => $sender === CsMessage::SENDER_CUSTOMER ? 'in' : 'out',
            'sender' => $sender,
            'type' => $body === null ? 'image' : 'text',
            'body' => $body,
            'source' => CsMessage::SOURCE_WEBHOOK,
            'sent_at' => $at,
        ]);
    }

    private function fake(string $model, array $script): FakeChatModel
    {
        $fake = new FakeChatModel($script);
        app(ChatModels::class)->fake($model, $fake);

        return $fake;
    }

    private function answer(array $payload = []): FakeChatModel
    {
        return $this->fake('claude-haiku-5-5', [FakeChatModel::json($payload + [
            'action' => 'reply', 'reply' => 'Boleh bayar guna FPX boss 🙏', 'category' => 'payment', 'entry_ids' => [],
        ])]);
    }

    private function respond(CsMessage $last, ?string $phone = self::PHONE, bool $answered = false): ?CsBotDraft
    {
        return app(CsResponder::class)->respond($last->id, new WhatsAppRecipient($phone, $phone === null ? '99@lid' : null), 'Ali', $answered);
    }

    public function test_only_shadow_queues_a_draft_after_the_burst_wait(): void
    {
        Queue::fake();
        $m = $this->msg(CsMessage::SENDER_CUSTOMER, 'boleh bayar guna tng?', '2026-11-05 04:00:00');

        app(CsResponder::class)->onCustomerMessage($m, WhatsAppRecipient::phone(self::PHONE), 'Ali', false);
        Queue::assertPushedOn('cs-assistant', DraftCsReplyJob::class, fn (DraftCsReplyJob $j) => $j->messageId === $m->id && $j->delay !== null);

        Queue::fake();
        CsAssistantSettings::current()->update(['mode' => CsAssistantSettings::MODE_OFF]);
        app(CsResponder::class)->onCustomerMessage($m, WhatsAppRecipient::phone(self::PHONE), 'Ali', false);
        Queue::assertNothingPushed();
    }

    public function test_the_last_message_drafts_once_for_the_whole_burst_and_nothing_is_sent(): void
    {
        $first = $this->msg(CsMessage::SENDER_CUSTOMER, 'bang', '2026-11-05 03:59:00');
        $last = $this->msg(CsMessage::SENDER_CUSTOMER, 'boleh bayar guna tng?', '2026-11-05 03:59:20');
        $fake = $this->answer();

        $this->assertNull($this->respond($first), 'an older message of the burst never drafts');
        $draft = $this->respond($last);

        $this->assertSame("bang\nboleh bayar guna tng?", $draft->question);
        $this->assertSame($first->id, $draft->first_message_id);
        $this->assertSame('reply', $draft->action);
        $this->assertSame('claude-haiku-5-5', $draft->model);
        $this->assertGreaterThan(0, $draft->cost_usd_micros);
        $this->assertCount(1, $fake->requests);
        $this->assertNull($this->respond($last), 'a redelivered event drafts nothing more');
        $this->assertSame(0, CustomerNotification::query()->count(), 'Shadow sends nothing');
    }

    public function test_no_draft_for_an_order_number_alone_an_ignored_chat_or_outreach(): void
    {
        $orderOnly = $this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER]', '2026-11-05 03:59:00', ['order_numbers' => ['PG-ABCDEF123456']]);
        $this->assertNull($this->respond($orderOnly));

        $ignored = $this->msg(CsMessage::SENDER_CUSTOMER, 'harga?', '2026-11-05 03:59:00', [], 'chat-b');
        CsIgnoredChat::query()->create(['chat_hash' => str_pad('chat-b', 64, '0')]);
        $this->assertNull($this->respond($ignored));

        $this->msg(CsMessage::SENDER_STAFF, 'Salam boss, nak jadi reseller?', '2026-11-05 03:00:00', [], 'chat-c');
        $outreach = $this->msg(CsMessage::SENDER_CUSTOMER, 'boleh', '2026-11-05 03:59:00', [], 'chat-c');
        $this->assertNull($this->respond($outreach));

        $this->assertSame(0, CsBotDraft::query()->count());
    }

    public function test_no_draft_for_what_the_inbound_service_answers_itself_but_a_real_question_still_drafts(): void
    {
        foreach (['STOP', 'start', 'Salam, saya nak terima update order [ORDER] di WhatsApp.', 'Salam, saya nak resit order [ORDER] di WhatsApp.'] as $i => $text) {
            $m = $this->msg(CsMessage::SENDER_CUSTOMER, $text, '2026-11-05 03:59:00', [], "auto-{$i}");
            $this->assertNull($this->respond($m), $text);
        }
        $this->assertSame(0, CsBotDraft::query()->count());

        $asked = $this->msg(CsMessage::SENDER_CUSTOMER, 'Salam, saya nak terima update order [ORDER] di WhatsApp. lama lagi ke?', '2026-11-05 03:59:00', [], 'auto-q');
        $this->assertNotNull($this->respond($asked));
    }

    public function test_a_failed_order_is_looked_up_and_forced_to_a_handover_under_its_own_brand(): void
    {
        $brand = Affiliate::query()->create(['business_name' => 'OhahaStore', 'markup_pct' => 0, 'status' => 'active']);
        $order = Order::factory()->forAffiliate($brand)->create(['delivery_status' => DeliveryStatus::Failed, 'paid_at' => now()->subMinutes(10)]);
        $m = $this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER] tak masuk lagi', '2026-11-05 03:59:00', ['order_numbers' => [$order->order_number]]);
        $fake = $this->answer();

        $draft = $this->respond($m);

        $this->assertSame('handover', $draft->action);
        $this->assertSame('order_failed', $draft->handover_reason);
        $this->assertSame($brand->id, $draft->affiliate_id);
        $this->assertStringContainsString('OhahaStore', $fake->requests[0]->system);
        $this->assertStringContainsString('delivery: failed', $fake->requests[0]->messages[0]['text']);
    }

    public function test_a_failed_order_still_hands_over_when_the_customer_also_names_a_newer_unpaid_retry(): void
    {
        $failed = Order::factory()->create(['delivery_status' => DeliveryStatus::Failed, 'paid_at' => now()->subMinutes(10)]);
        $retry = Order::factory()->create(['payment_status' => PaymentStatus::Failed]);
        $m = $this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER] [ORDER] tolong cek', '2026-11-05 03:59:00', ['order_numbers' => [$failed->order_number, $retry->order_number]]);
        $this->answer();

        $draft = $this->respond($m);

        $this->assertSame('handover', $draft->action);
        $this->assertSame('order_failed', $draft->handover_reason);
    }

    /** A paid order of the customer in chat 99@lid, whose number WhatsApp hides but has proven to be PHONE. */
    private function openOrder(array $extra = []): Order
    {
        WhatsappContact::query()->firstOrCreate(['chat_id' => '99@lid'], ['phone' => self::PHONE, 'opted_in_at' => now(), 'opt_in_source' => WhatsappContact::SOURCE_LID_MATCH]);

        return Order::factory()->create($extra + [
            'customer_phone_msisdn' => self::PHONE, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now()->subMinutes(82),
            'delivery_status' => DeliveryStatus::PartiallyDelivered,
        ]);
    }

    private function asks(string $text, ?string $phone = null): ?CsBotDraft
    {
        return $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, $text, '2026-11-05 03:59:00'), $phone);
    }

    /** PG-G3DLT4ZD6XQO, 2026-12-27: half the order failed, the bot said to wait and staff heard nothing. */
    public function test_a_failed_order_the_customer_did_not_name_still_reaches_staff(): void
    {
        $order = $this->openOrder();
        $fake = $this->answer(['reply' => 'Tunggu beberapa minit ya', 'category' => 'order_status']);

        $draft = $this->asks('kenapa dapat 3 ribu uc je');

        $this->assertSame(['handover', 'order_failed'], [$draft->action, $draft->handover_reason]);
        $this->assertSame([$order->order_number], $draft->order_numbers);
        $this->assertSame($order->affiliate_id, $draft->affiliate_id);
        $this->assertStringContainsString('did not name an order', $fake->requests[0]->messages[0]['text']);
        $this->assertStringNotContainsString($order->order_number, $fake->requests[0]->messages[0]['text']);
    }

    public function test_a_found_order_never_takes_over_a_question_about_something_else(): void
    {
        $this->openOrder();
        $this->answer(['reply' => 'Harga ada di website kami boss', 'category' => 'price_package']);

        $this->assertSame('reply', $this->asks('660 uc berapa?')->action);
    }

    public function test_only_an_open_order_of_the_proven_customer_is_found(): void
    {
        $this->openOrder(['delivery_status' => DeliveryStatus::Delivered, 'delivered_at' => now()]);
        $this->openOrder(['payment_status' => PaymentStatus::Pending, 'paid_at' => null, 'delivery_status' => DeliveryStatus::NotStarted]);
        $this->openOrder(['is_test' => true]);
        $this->openOrder(['customer_phone_msisdn' => '60199999999']);
        $refunded = $this->openOrder(['delivery_status' => DeliveryStatus::Failed]);
        Voucher::query()->create(['order_id' => $refunded->id, 'affiliate_id' => $refunded->affiliate_id, 'code' => 'VC-TEST000001', 'customer_email' => 'a@example.com', 'amount' => 1000, 'remaining' => 1000, 'status' => 'active', 'reason' => 'order failed']);

        $this->assertNull(CsChatContext::openOrderOf(new WhatsAppRecipient(null, '99@lid')));

        $processing = $this->openOrder(['delivery_status' => DeliveryStatus::Pending, 'paid_at' => now()]);
        $this->assertSame($processing->order_number, CsChatContext::openOrderOf(new WhatsAppRecipient(null, '99@lid')));
        $this->assertSame($processing->order_number, CsChatContext::openOrderOf(WhatsAppRecipient::phone(self::PHONE)), 'a number WhatsApp shows needs no proof');
        $this->assertNull(CsChatContext::openOrderOf(new WhatsAppRecipient(null, '77@lid')), 'a chat nobody has proven finds nothing');

        $failed = $this->openOrder(['delivery_status' => DeliveryStatus::Failed]);
        $this->openOrder(['delivery_status' => DeliveryStatus::Pending, 'paid_at' => now()]);
        $this->assertSame($failed->order_number, CsChatContext::openOrderOf(new WhatsAppRecipient(null, '99@lid')), 'the one that needs a person wins');
    }

    public function test_an_order_the_customer_named_is_never_swapped_for_another(): void
    {
        $this->openOrder();
        $named = Order::factory()->create(['payment_status' => PaymentStatus::Paid, 'delivery_status' => DeliveryStatus::Delivered]);
        $this->answer(['category' => 'order_status']);
        $last = $this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER] dah siap ke', '2026-11-05 03:59:00', ['order_numbers' => [$named->order_number]]);

        $draft = $this->respond($last, null);

        $this->assertSame([[$named->order_number], 'reply'], [$draft->order_numbers, $draft->action]);
    }

    public function test_reaching_the_daily_cap_switches_the_mode_off_and_drafts_nothing(): void
    {
        CsAssistantSettings::current()->update(['daily_cost_cap_sen' => 100]);
        // RM1 at 4.5 MYR/USD is about $0.23 = 230,000 micros.
        CsBotDraft::query()->create($this->draftRow(['cost_usd_micros' => 300_000, 'last_message_id' => 999]));
        $m = $this->msg(CsMessage::SENDER_CUSTOMER, 'harga ml?', '2026-11-05 03:59:00');

        $this->assertNull($this->respond($m));

        $settings = CsAssistantSettings::current();
        $this->assertSame(CsAssistantSettings::MODE_OFF, $settings->mode);
        $this->assertNotNull($settings->cost_cap_tripped_at);
    }

    public function test_no_draft_while_staff_have_the_chat(): void
    {
        $this->msg(CsMessage::SENDER_CUSTOMER, 'order sy x masuk', '2026-11-05 01:00:00');
        $this->msg(CsMessage::SENDER_STAFF, 'jap kita check', '2026-11-05 01:05:00');
        $during = $this->msg(CsMessage::SENDER_CUSTOMER, 'ok baik', '2026-11-05 02:00:00');
        $this->answer();
        $this->assertNull($this->respond($during), 'staff replied an hour ago: Live would stay silent');

        $this->travelTo('2026-11-05 13:07:00');
        $after = $this->msg(CsMessage::SENDER_CUSTOMER, 'boleh bayar guna tng?', '2026-11-05 13:06:00');
        $this->assertNotNull($this->respond($after), 'past the 12-hour takeover');
    }

    public function test_a_paid_order_is_described_rather_than_a_newer_unpaid_one(): void
    {
        $paid = Order::factory()->create(['paid_at' => now()->subMinutes(2)]);
        $unpaid = Order::factory()->create(['payment_status' => PaymentStatus::Failed]);

        $facts = CsChatContext::orderFacts([$paid->order_number, $unpaid->order_number]);

        $this->assertSame('paid', $facts['payment_status']);
    }

    private function draftRow(array $extra = []): array
    {
        return $extra + [
            'chat_hash' => str_pad(self::CHAT, 64, '0'), 'last_message_id' => 1, 'first_message_id' => 1, 'question' => 'q',
            'asked_at' => now(), 'model' => 'claude-haiku-5-5', 'action' => 'reply', 'reply' => 'r', 'category' => 'payment',
        ];
    }

    private function live(array $settings = []): void
    {
        CsAssistantSettings::current()->update($settings + ['mode' => CsAssistantSettings::MODE_LIVE]);
        WhatsAppGroup::query()->create(['owner_type' => WhatsAppGroup::OWNER_CS_STAFF, 'owner_id' => 0, 'whatsapp_group_id' => 'staff@g.us']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true]);
        config(['services.openwa.cs_session_id' => 'cs']);
    }

    private function ask(string $text = 'boleh bayar guna tng?', array $extra = []): CsMessage
    {
        return $this->msg(CsMessage::SENDER_CUSTOMER, $text, now()->subMinute()->toDateTimeString(), $extra);
    }

    /** @return list<string> */
    private function sent(string $event = WhatsAppOutbox::EVENT_CS_REPLY): array
    {
        return CustomerNotification::query()->where('event', $event)->orderBy('id')->pluck('message')->all();
    }

    public function test_live_sends_the_answer_to_the_customer_and_links_it_to_the_draft(): void
    {
        Queue::fake();
        $this->live();
        $this->answer();

        $draft = $this->respond($this->ask());

        $sent = CustomerNotification::query()->sole();
        $this->assertSame(['Boleh bayar guna FPX boss 🙏', self::PHONE, CustomerNotification::STATUS_QUEUED], [$sent->message, $sent->phone, $sent->status]);
        $this->assertSame($sent->id, $draft->customer_notification_id);
        $this->assertFalse(WhatsAppOutbox::isSuperseded($sent));
        $this->assertSame(0, CsHandover::query()->count());
    }

    public function test_a_hidden_number_is_answered_in_its_own_chat(): void
    {
        Queue::fake();
        $this->live();
        $this->answer();

        $this->respond($this->ask(), phone: null);

        $this->assertSame([null, '99@lid'], [CustomerNotification::query()->sole()->phone, CustomerNotification::query()->sole()->chat_id]);
    }

    /** @return array<string, array{0: callable(self, CsMessage): void}> */
    public static function overtaking(): array
    {
        return [
            'staff replied' => [fn (self $t) => $t->msg(CsMessage::SENDER_STAFF, 'jap boss', now()->toDateTimeString())],
            'the customer wrote again' => [fn (self $t) => $t->msg(CsMessage::SENDER_CUSTOMER, 'eh takpe', now()->toDateTimeString())],
            'switched off' => [fn (self $t) => CsAssistantSettings::current()->update(['mode' => CsAssistantSettings::MODE_OFF])],
            'the category went off' => [fn (self $t) => CsAssistantSettings::current()->update(['categories_off' => ['payment']])],
        ];
    }

    #[DataProvider('overtaking')]
    public function test_a_queued_answer_is_dropped_when_the_chat_is_no_longer_its_own(callable $happens): void
    {
        Queue::fake();
        $this->live();
        $this->answer();
        $this->respond($this->ask());
        $row = CustomerNotification::query()->sole();

        $happens($this);
        (new SendCustomerWhatsAppJob($row->id))->handle();

        $this->assertSame(CustomerNotification::STATUS_SUPERSEDED, $row->refresh()->status);
    }

    public function test_staff_writing_while_the_model_thinks_stops_the_answer_and_the_handover(): void
    {
        Queue::fake();
        $this->live();
        $model = new class(fn () => $this->msg(CsMessage::SENDER_STAFF, 'jap boss', now()->toDateTimeString())) implements ChatModel
        {
            public function __construct(private \Closure $meanwhile) {}

            public function complete(ChatRequest $request): ChatResponse
            {
                ($this->meanwhile)();

                return FakeChatModel::json(['action' => 'handover', 'reply' => 'x', 'handover_reason' => 'no_knowledge', 'category' => 'other', 'entry_ids' => []]);
            }
        };
        app(ChatModels::class)->fake('claude-haiku-5-5', $model);

        $draft = $this->respond($this->ask());

        $this->assertNotNull($draft, 'kept, so its cost is counted');
        $this->assertSame([null, null], [$draft->customer_notification_id, $draft->cs_handover_id]);
        $this->assertSame(0, CustomerNotification::query()->count());
    }

    public function test_a_handover_uses_the_fixed_text_and_the_assistant_then_stays_silent(): void
    {
        Queue::fake();
        $this->live();
        $this->answer(['action' => 'handover', 'handover_reason' => 'no_knowledge', 'reply' => 'MODEL TEXT']);

        $draft = $this->respond($this->ask('boleh tukar ID lepas bayar?'));

        $handover = CsHandover::query()->sole();
        $this->assertSame($handover->id, $draft->cs_handover_id);
        $this->assertSame(['no_knowledge', 'Ali', '6789'], [$handover->reason, $handover->customer_name, $handover->phone_last4]);
        $this->assertStringContainsString('saya dah pass pada team', $this->sent()[0]);
        $this->assertStringContainsString('boleh tukar ID', $this->sent(WhatsAppOutbox::EVENT_CS_STAFF_POST)[0]);

        $this->travel(2)->minutes();
        $this->assertNull($this->respond($this->ask('hello?')), 'staff have it');
    }

    public function test_a_category_switched_off_goes_to_staff(): void
    {
        Queue::fake();
        $this->live(['categories_off' => ['payment']]);
        $this->answer();

        $this->assertSame(['handover', 'category_off'], [($d = $this->respond($this->ask()))->action, $d->handover_reason]);
        $this->assertSame('category_off', CsHandover::query()->sole()->reason);
    }

    public function test_the_next_question_stands_alone_and_the_model_reads_what_was_said(): void
    {
        Queue::fake();
        $this->live();
        $order = Order::factory()->create(['paid_at' => now()->subMinutes(5)]);
        $fake = $this->fake('claude-haiku-5-5', [
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Tengah proses boss', 'category' => 'order_status', 'entry_ids' => []]),
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Sama-sama', 'category' => 'other', 'entry_ids' => []]),
        ]);
        $this->respond($this->ask('[ORDER] lama lagi ke', ['order_numbers' => [$order->order_number]]));

        $this->travel(3)->minutes();
        $draft = $this->respond($this->ask('dah siap ke'));

        $this->assertSame('dah siap ke', $draft->question, 'the answered question is not asked again');
        $this->assertSame([$order->order_number], $draft->order_numbers, 'still about the order named before');
        $turn = $fake->requests[1]->messages[0]['text'];
        $this->assertStringContainsString("Customer: [ORDER] lama lagi ke\nYou: Tengah proses boss", $turn);
        $this->assertStringContainsString('delivery: ', $turn);
    }

    public function test_an_unsent_answer_does_not_close_its_question(): void
    {
        Queue::fake();
        $this->live();
        $this->fake('claude-haiku-5-5', array_fill(0, 2, FakeChatModel::json(['action' => 'reply', 'reply' => 'ok', 'category' => 'other', 'entry_ids' => []])));
        $this->respond($this->ask('soalan satu'));
        CustomerNotification::query()->update(['status' => CustomerNotification::STATUS_SUPERSEDED]);

        $this->travel(2)->minutes();

        $this->assertSame("soalan satu\nsoalan dua", $this->respond($this->ask('soalan dua'))->question);
    }

    public function test_a_picture_is_asked_for_its_order_number_once_then_goes_to_staff(): void
    {
        Queue::fake();
        $this->live();
        $picture = fn () => $this->msg(CsMessage::SENDER_CUSTOMER, null, now()->subMinute()->toDateTimeString());

        $draft = $this->respond($picture());
        $this->assertSame(['reply', null], [$draft->action, $draft->model]);
        $this->assertStringContainsString('email resit', $this->sent()[0]);

        $this->travel(2)->minutes();
        $this->assertSame('unreadable', $this->respond($picture())->handover_reason);
    }

    public function test_a_voice_note_goes_to_staff_and_a_sticker_to_nobody(): void
    {
        Queue::fake();
        $this->live();

        $this->assertNull($this->respond($this->msg(CsMessage::SENDER_CUSTOMER, null, now()->subMinute()->toDateTimeString(), ['type' => 'sticker'], 'chat-s')));
        $this->assertSame('unreadable', $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, null, now()->subMinute()->toDateTimeString(), ['type' => 'voice'], 'chat-v'))->handover_reason);
    }

    public function test_an_order_number_alone_reaches_staff_only_when_the_order_needs_a_person(): void
    {
        Queue::fake();
        $this->live();
        $failed = Order::factory()->create(['delivery_status' => DeliveryStatus::Failed, 'paid_at' => now()->subMinutes(10)]);
        $fine = Order::factory()->create(['paid_at' => now()->subMinutes(2)]);

        $this->assertNull($this->respond($this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER]', now()->subMinute()->toDateTimeString(), ['order_numbers' => [$fine->order_number]], 'chat-f')));
        $this->respond($this->ask('[ORDER]', ['order_numbers' => [$failed->order_number]]));

        $this->assertSame(['order_failed', $failed->order_number], [CsHandover::query()->sole()->reason, CsHandover::query()->sole()->order_number]);
    }

    public function test_a_customer_outside_malaysia_goes_to_staff_in_english(): void
    {
        Queue::fake();
        $this->live();
        $this->travelTo('2026-11-05 20:00:00'); // 04:00 in Malaysia

        $this->respond($this->ask('how long?'), phone: '6591234567');

        $this->assertSame('foreign', CsHandover::query()->sole()->reason);
        $this->assertStringContainsString('online from 11 am to 2 am (Malaysia time)', $this->sent()[0]);
    }

    public function test_the_order_decides_the_region_before_the_number_does(): void
    {
        $sg = Order::factory()->create(['region' => 'SG']);
        $my = Order::factory()->create();

        $this->assertTrue(CsChatContext::isForeign([$sg->order_number], self::PHONE));
        $this->assertFalse(CsChatContext::isForeign([$my->order_number], '6591234567'));
        $this->assertFalse(CsChatContext::isForeign([], null), 'a hidden number counts as Malaysian');
    }

    public function test_the_eleventh_reply_in_an_hour_is_a_handover(): void
    {
        Queue::fake();
        $this->live();
        foreach (range(1, CsResponder::REPLIES_PER_HOUR) as $i) {
            $row = app(WhatsAppOutbox::class)->enqueue(CustomerNotification::SESSION_CUSTOMER_SUPPORT, WhatsAppOutbox::EVENT_CS_REPLY, "x{$i}", 'ok', self::PHONE);
            CsBotDraft::query()->create($this->draftRow(['last_message_id' => 1000 + $i, 'customer_notification_id' => $row->id]));
        }

        $this->assertSame('reply_cap', $this->respond($this->ask())->handover_reason);
    }

    public function test_live_reaches_staff_when_the_ai_cannot_answer(): void
    {
        Queue::fake();
        $this->live();
        $order = Order::factory()->create(['delivery_status' => DeliveryStatus::Failed, 'paid_at' => now()->subMinutes(10)]);
        $this->fake('claude-haiku-5-5', [new ChatModelException('no credit')]);

        $this->respond($this->ask('[ORDER] mana', ['order_numbers' => [$order->order_number]]));
        $this->assertSame('order_failed', CsHandover::query()->sole()->reason, 'the order still says why');

        config(['services.anthropic.api_key' => null]);
        $this->assertSame('model_error', $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, 'hai', now()->subMinute()->toDateTimeString(), [], 'chat-k'))->handover_reason);
    }

    public function test_a_question_whose_turn_came_too_late_gets_staff_not_an_answer(): void
    {
        Queue::fake();
        $this->live();

        $this->assertSame('model_error', $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, 'hai', now()->subMinutes(20)->toDateTimeString()))->handover_reason);
    }

    public function test_a_question_staff_gave_back_is_not_asked_again_with_the_next_one(): void
    {
        Queue::fake();
        $this->live();
        $this->answer(['action' => 'handover', 'handover_reason' => 'wants_human', 'reply' => null]);
        $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, 'nak cakap dengan orang', '2026-11-05 03:59:30'));
        $handover = CsHandover::query()->sole();

        $this->travelTo('2026-11-05 04:10:00');
        $this->assertNull($this->respond($this->msg(CsMessage::SENDER_CUSTOMER, 'hello?', '2026-11-05 04:09:50')), 'staff have the chat');
        $this->assertTrue(app(CsHandovers::class)->giveBack($handover));

        $this->travelTo('2026-11-05 04:11:00');
        $fake = $this->answer();
        $draft = $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, 'boleh bayar guna fpx?', '2026-11-05 04:10:30'));

        $this->assertSame("hello?\nboleh bayar guna fpx?", $draft->question);
        $this->assertStringContainsString("Customer: nak cakap dengan orang\nTeam: (dealt with the request above", $fake->requests[0]->messages[0]['text']);
        $this->assertNotNull($draft->customer_notification_id);
        $this->assertSame(1, CsHandover::query()->count());
    }

    public function test_an_answer_that_never_went_out_is_handed_over_once(): void
    {
        Queue::fake();
        $this->live();
        $this->answer();
        $draft = $this->respond($this->ask());
        $draft->notification->update(['status' => CustomerNotification::STATUS_EXPIRED]);

        $this->artisan('cs:follow-up-handovers')->assertSuccessful();
        $this->artisan('cs:follow-up-handovers')->assertSuccessful();

        $handover = CsHandover::query()->sole();
        $this->assertSame(['not_sent', $handover->id], [$handover->reason, $draft->refresh()->cs_handover_id]);
    }

    public function test_a_job_that_dies_still_hands_over(): void
    {
        Queue::fake();
        $this->live();
        $m = $this->ask();

        (new DraftCsReplyJob($m->id, WhatsAppRecipient::phone(self::PHONE), 'Ali'))->failed(null);

        $this->assertSame('model_error', CsHandover::query()->sole()->reason);
    }

    public function test_what_the_inbound_service_answered_is_not_answered_again_but_the_question_before_it_is(): void
    {
        Queue::fake();
        $this->live();
        $this->assertNull($this->respond($this->ask('NIGHT MARKET ON'), answered: true));

        $this->answer();
        $this->msg(CsMessage::SENDER_CUSTOMER, 'boleh guna tng?', now()->subSeconds(50)->toDateTimeString(), [], 'chat-q');
        $last = $this->msg(CsMessage::SENDER_CUSTOMER, 'START', now()->subSeconds(40)->toDateTimeString(), [], 'chat-q');
        $this->assertSame('boleh guna tng?', $this->respond($last, answered: true)->question);
    }

    public function test_drafts_are_pruned_after_90_days(): void
    {
        $old = CsBotDraft::query()->create($this->draftRow(['last_message_id' => 1]));
        $old->forceFill(['created_at' => now()->subDays(PruneCsMessagesCommand::DRAFT_RETENTION_DAYS + 1)])->save();
        CsBotDraft::query()->create($this->draftRow(['last_message_id' => 2]));

        $this->artisan('cs:prune-messages')->assertSuccessful();

        $this->assertSame([2], CsBotDraft::query()->pluck('last_message_id')->all());
    }

    public function test_three_failures_in_a_row_tell_everyone_once_until_an_answer_succeeds(): void
    {
        Queue::fake();
        $this->live();
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->twice()
            ->withArgs(fn (string $subject, string $message) => str_contains($message, 'credit balance is too low'));
        $down = new ChatModelException('credit balance is too low');
        $ok = FakeChatModel::json(['action' => 'reply', 'reply' => 'ok', 'category' => 'other', 'entry_ids' => []]);
        $this->fake('claude-haiku-5-5', [$down, $down, $ok, $down, $down, $down, $down, $ok, $down, $down, $down]);
        $say = fn (int $i) => $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, 'hai', now()->subMinute()->toDateTimeString(), [], "chat-{$i}-"));
        $failing = fn () => CsAssistantSettings::current()->failing_since !== null;
        $posts = fn () => collect($this->sent(WhatsAppOutbox::EVENT_CS_STAFF_POST))->filter(fn (string $m) => str_contains($m, 'Bot tak dapat menjawab*'."\n".'Semua'))->count();

        foreach (range(1, 5) as $i) {
            $say($i);
        }
        $this->assertFalse($failing(), 'never three in a row yet');
        $say(6);
        $say(7);
        $this->assertTrue($failing());
        $this->assertSame(1, $posts());

        $say(8);
        $this->assertFalse($failing(), 'an answer succeeded');
        foreach (range(9, 11) as $i) {
            $say($i);
        }
        $this->assertSame(2, $posts());
    }

    public function test_reaching_the_cap_in_live_hands_this_chat_over_and_tells_the_group(): void
    {
        Queue::fake();
        $this->live(['daily_cost_cap_sen' => 100]);
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once();
        CsBotDraft::query()->create($this->draftRow(['cost_usd_micros' => 300_000, 'last_message_id' => 999]));

        $this->respond($this->ask());

        $this->assertSame(CsAssistantSettings::MODE_OFF, CsAssistantSettings::current()->mode);
        $this->assertSame('model_error', CsHandover::query()->sole()->reason);
        $this->assertStringContainsString('had kos harian', implode($this->sent(WhatsAppOutbox::EVENT_CS_STAFF_POST)));
    }

    /** 2026-12-31 addendum, 2: nothing can be looked up, so only a person can find the order. */
    public function test_a_problem_with_an_order_number_that_matches_no_order_reaches_staff(): void
    {
        $fake = $this->answer(['reply' => 'Boleh bagi nombor order boss?', 'category' => 'order_status']);

        $draft = $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER] uc tak cukup', '2026-11-05 03:59:00', ['order_numbers' => ['PG-ABCDEF999999']]));

        $this->assertSame(['handover', 'order_not_found'], [$draft->action, $draft->handover_reason]);
        $this->assertStringContainsString('matches no order', $fake->requests[0]->messages[0]['text']);
    }

    public function test_a_number_that_matches_no_order_never_takes_over_another_question(): void
    {
        $this->answer(['reply' => 'Harga ada di website kami boss', 'category' => 'price_package']);

        $this->assertSame('reply', $this->respond($this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER] 660 uc berapa', '2026-11-05 03:59:00', ['order_numbers' => ['PG-ABCDEF999999']]))->action);
    }

    public function test_only_a_number_that_matches_no_order_is_left_to_the_not_found_reply(): void
    {
        $this->assertNull($this->respond($this->msg(CsMessage::SENDER_CUSTOMER, '[ORDER]', '2026-11-05 03:59:00', ['order_numbers' => ['PG-ABCDEF999999']])));
    }
}
