<?php

namespace Tests\Feature\Services\CsAssistant;

use App\Models\Affiliate;
use App\Models\CsAssistantSettings;
use App\Models\CsHandover;
use App\Models\CsMessage;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppPendingLink;
use App\Services\CsAssistant\CsChatContext;
use App\Services\CsAssistant\CsMessageRecorder;
use App\Services\CsAssistant\CsTakeover;
use App\Services\CsAssistant\Handover\CsHandovers;
use App\Services\CsAssistant\Handover\CsStaffHours;
use App\Services\Notification\WhatsAppOutbox;
use App\Services\Notification\WhatsAppRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** ADR-136 2026-12-26 addendum, decisions 8 to 10: the handover to staff. */
class CsHandoverTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '60123456789@c.us';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->at('15:00');
    }

    private function at(string $malaysiaTime, string $day = '2026-12-28'): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} {$malaysiaTime}", 'Asia/Kuala_Lumpur')->utc());
    }

    private function group(): void
    {
        WhatsAppGroup::query()->create(['owner_type' => WhatsAppGroup::OWNER_CS_STAFF, 'owner_id' => 0, 'whatsapp_group_id' => 'staff@g.us']);
    }

    private function open(string $chat = self::CHAT, array $overrides = []): ?CsHandover
    {
        return app(CsHandovers::class)->open(...$overrides + [
            'chatHash' => CsMessageRecorder::chatHash($chat),
            'customer' => WhatsAppRecipient::phone('60123456789'),
            'reason' => 'order_failed',
            'messages' => ['uc saya tak masuk', 'ID 51049607'],
            'customerName' => 'Ali',
            'orderNumber' => 'PG-ABCDEF123456',
        ]);
    }

    private function staffReplies(string $chat = self::CHAT): void
    {
        app(CsMessageRecorder::class)->recordOutbound($chat, 'WA'.uniqid(), 'text', 'kejap ya', now(), CsMessage::SENDER_STAFF, null, CsMessage::SOURCE_WEBHOOK);
    }

    private function posts(): array
    {
        return CustomerNotification::query()->where('event', WhatsAppOutbox::EVENT_CS_STAFF_POST)->orderBy('id')->pluck('message')->all();
    }

    public function test_the_customer_and_the_group_are_told_once(): void
    {
        $this->group();

        $this->assertNotNull($this->open());
        $this->assertNull($this->open(), 'the chat already waits for staff');

        $customer = CustomerNotification::query()->where('event', WhatsAppOutbox::EVENT_CS_REPLY)->sole();
        $this->assertSame(CustomerNotification::SESSION_CUSTOMER_SUPPORT, $customer->session);
        $this->assertSame('60123456789', $customer->phone);
        $this->assertStringContainsString('saya dah pass pada team', $customer->message);
        $this->assertStringNotContainsString('online pukul', $customer->message);

        $post = CustomerNotification::query()->where('event', WhatsAppOutbox::EVENT_CS_STAFF_POST)->sole();
        $this->assertSame([CustomerNotification::SESSION_BOT, 'staff@g.us'], [$post->session, $post->chat_id]);
        foreach (['Order gagal', 'PG-ABCDEF123456', 'Ali (hujung 6789)', 'uc saya tak masuk'] as $expected) {
            $this->assertStringContainsString($expected, $post->message);
        }
        // Masked: neither the full phone nor the player ID reaches the group.
        $this->assertStringNotContainsString('60123456789', $post->message);
        $this->assertStringNotContainsString('51049607', $post->message);
        $this->assertSame(WhatsAppOutbox::LANE_REPLY, WhatsAppOutbox::laneFor($post->event));
    }

    public function test_a_customers_text_cannot_imitate_the_posts_layout(): void
    {
        $this->group();
        $this->open(overrides: ['customerName' => "Ali*\nOrder: PG-FAKE", 'messages' => ["hi\n🔔 *Selesai*"]]);

        $lines = explode("\n", $this->posts()[0]);
        $this->assertCount(6, $lines);
        $this->assertSame(2, substr_count($this->posts()[0], '*'));
    }

    public function test_a_customer_whose_payment_is_in_doubt_is_told_not_to_pay_again(): void
    {
        $this->group();
        $this->open(overrides: ['reason' => 'payment_claimed']);
        $this->open('60111111111@c.us', ['reason' => 'payment_claimed', 'malaysian' => false]);

        $texts = CustomerNotification::query()->where('event', WhatsAppOutbox::EVENT_CS_REPLY)->orderBy('id')->pluck('message');
        $this->assertStringContainsString('saya dah pass pada team', $texts[0]);
        $this->assertStringContainsString('Jangan bayar semula dulu', $texts[0]);
        $this->assertStringContainsString("don't pay again", $texts[1]);
        $this->assertStringContainsString('Kata dah bayar, order belum dibayar', $this->posts()[0]);
    }

    public function test_outside_staff_hours_the_customer_hears_when_staff_are_online(): void
    {
        $this->at('03:00');
        $this->open();

        $this->assertStringContainsString('online dari 11 pagi sampai 2 pagi', CustomerNotification::query()->sole()->message);
    }

    public function test_a_customer_outside_malaysia_hears_the_hours_in_english(): void
    {
        $this->at('03:00');
        $this->open(overrides: ['malaysian' => false]);

        $this->assertStringContainsString('from 11 am to 2 am (Malaysia time)', CustomerNotification::query()->sole()->message);
    }

    public function test_a_text_the_founder_wrote_is_not_replaced_by_the_new_default(): void
    {
        $migration = require database_path('migrations/2027_01_11_100000_say_until_when_cs_staff_are_online.php');
        $migration->down();
        CsAssistantSettings::current()->update(['handover_text_closed' => 'Ayat sendiri {opens}']);
        $migration->up();
        $this->assertSame('Ayat sendiri {opens}', CsAssistantSettings::query()->sole()->handover_text_closed);

        $migration->down();
        CsAssistantSettings::query()->update(['handover_text_closed' => $migration::OLD]);
        $migration->up();
        $this->assertSame($migration::NEW, CsAssistantSettings::query()->sole()->handover_text_closed);
    }

    public function test_without_a_group_or_a_visible_number_the_handover_is_still_kept(): void
    {
        $handover = $this->open(overrides: ['customer' => new WhatsAppRecipient(null, '99@lid'), 'customerName' => null]);

        $this->assertNull($handover->phone_last4);
        $this->assertSame([], $this->posts());
        $this->assertSame('99@lid', CustomerNotification::query()->sole()->chat_id);
    }

    public function test_a_staff_reply_closes_it_and_a_later_one_can_open(): void
    {
        $this->open();
        $this->staffReplies('60999999999@c.us');
        $this->assertSame(1, CsHandover::query()->open()->count(), 'another chat changes nothing');

        $this->staffReplies();

        $this->assertSame(CsHandover::CLOSED_BY_STAFF, CsHandover::query()->sole()->closed_by);
        $this->assertNotNull($this->open());
    }

    public function test_a_staff_message_from_before_it_opened_does_not_close_it(): void
    {
        $this->open();

        app(CsMessageRecorder::class)->recordOutbound(self::CHAT, 'WA-LATE', 'text', 'ok boss', now()->subHour(), CsMessage::SENDER_STAFF, null, CsMessage::SOURCE_WEBHOOK);

        $this->assertSame(1, CsHandover::query()->open()->count());
    }

    public function test_our_own_send_does_not_close_it(): void
    {
        $this->open();
        app(CsMessageRecorder::class)->recordOutbound(self::CHAT, 'WA1', 'text', 'receipt', now(), CsMessage::SENDER_SYSTEM, null, CsMessage::SOURCE_WEBHOOK);

        $this->assertSame(1, CsHandover::query()->open()->count());
    }

    public function test_staff_are_reminded_once_after_the_wait(): void
    {
        $this->group();
        $this->open();
        $handovers = app(CsHandovers::class);

        $this->travel(29)->minutes();
        $this->assertSame(0, $handovers->remind());
        $this->travel(1)->minutes();
        $this->assertSame(1, $handovers->remind());
        $this->assertSame(0, $handovers->remind());

        $this->assertCount(2, $this->posts());
        $this->assertStringContainsString('Belum dibalas (1)', $this->posts()[1]);
    }

    public function test_a_night_handover_waits_for_opening_then_all_share_one_reminder(): void
    {
        $this->group();
        $this->at('03:00');
        $this->open();
        $this->at('10:58');
        $this->open('60111111111@c.us');
        $this->at('10:59');
        $this->assertSame(0, app(CsHandovers::class)->remind());

        $this->at('11:00');
        $this->assertSame(2, app(CsHandovers::class)->remind());
        $this->assertCount(3, $this->posts());
    }

    public function test_after_a_day_nobody_attended_the_chat_goes_back(): void
    {
        $this->open();
        $this->travel(24)->hours();
        $this->artisan('cs:follow-up-handovers')->assertSuccessful();

        $this->assertSame(CsHandover::CLOSED_NOT_ATTENDED, CsHandover::query()->sole()->closed_by);
    }

    /** @return array<string, array{string, bool}> */
    public static function clock(): array
    {
        return [
            'before opening' => ['10:59', false], 'opening' => ['11:00', true], 'evening' => ['23:30', true],
            'after midnight' => ['01:59', true], 'closing' => ['02:00', false],
        ];
    }

    #[DataProvider('clock')]
    public function test_staff_hours_cross_midnight(string $time, bool $open): void
    {
        $this->at($time);
        $this->assertSame($open, CsStaffHours::current()->isOpen(now()));
    }

    public function test_staff_hours_within_one_day(): void
    {
        CsAssistantSettings::current()->update(['staff_opens_at' => '09:30', 'staff_closes_at' => '18:00']);
        $this->at('19:00');
        $this->assertFalse(CsStaffHours::current()->isOpen(now()));
        $this->assertSame('9.30 pagi', CsStaffHours::current()->opensInWords());
    }

    public function test_a_handover_text_is_dropped_after_five_minutes_and_a_group_post_is_not(): void
    {
        $this->group();
        $this->open();
        [$customer, $post] = [CustomerNotification::query()->where('event', WhatsAppOutbox::EVENT_CS_REPLY)->sole(), CustomerNotification::query()->where('event', WhatsAppOutbox::EVENT_CS_STAFF_POST)->sole()];

        $this->assertTrue(WhatsAppOutbox::expiresAt($customer)->eq($customer->created_at->addMinutes(5)));
        $this->assertTrue(WhatsAppOutbox::expiresAt($post)->eq($post->created_at->addDays(2)));
    }

    public function test_a_send_without_an_order_does_not_hide_the_chats_brand(): void
    {
        $brand = Affiliate::query()->create(['business_name' => 'OhahaStore', 'markup_pct' => 0, 'status' => 'active']);
        $order = Order::factory()->forAffiliate($brand)->create();
        $rows = collect([$order->id, null])->map(fn (?int $orderId, int $i) => CustomerNotification::query()->create([
            'session' => 'customer_support', 'event' => 'x', 'dedupe_key' => "k{$i}", 'order_id' => $orderId, 'phone' => '60123456789', 'message' => 'm', 'status' => 'sent',
        ]));
        $chat = $rows->map(fn (CustomerNotification $n, int $i) => CsMessage::query()->create([
            'wa_message_id' => "S{$i}", 'chat_hash' => 'c', 'direction' => 'out', 'sender' => 'system', 'type' => 'text',
            'customer_notification_id' => $n->id, 'source' => 'webhook', 'sent_at' => now()->subMinutes(10 - $i),
        ]));
        $question = CsMessage::query()->create(['wa_message_id' => 'Q', 'chat_hash' => 'c', 'direction' => 'in', 'sender' => 'customer', 'type' => 'text', 'body' => 'hi', 'source' => 'webhook', 'sent_at' => now()]);

        $this->assertSame($brand->id, CsChatContext::brand([], $chat->push($question), $question));
    }

    /** The group's answer to one message typed in it, or null when it stayed silent. */
    private function groupSays(string $text, string $group = 'staff@g.us'): ?string
    {
        config(['services.openwa.webhook_secret' => 's', 'services.openwa.session_id' => 'bot']);
        $last = (int) CustomerNotification::query()->max('id');
        $payload = json_encode(['event' => 'message.received', 'sessionId' => 'bot', 'data' => [
            'kind' => 'group', 'chatId' => $group, 'from' => $group, 'author' => '60177777777@c.us', 'body' => $text, 'id' => uniqid('M'), 'fromMe' => false,
        ]]);
        $this->call('POST', '/api/webhooks/openwa', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_OPENWA_SIGNATURE' => 'sha256='.hash_hmac('sha256', $payload, 's')], $payload)->assertOk();

        return CustomerNotification::query()->where('id', '>', $last)->where('chat_id', $group)->value('message');
    }

    private function held(): bool
    {
        return CsTakeover::at(CsMessageRecorder::chatHash(self::CHAT), now());
    }

    public function test_the_group_gives_a_chat_back_after_a_staff_reply_until_staff_write_again(): void
    {
        $this->group();
        $id = $this->open()->id;
        $this->assertStringContainsString(".bot {$id}", $this->posts()[0]);
        $this->travel(5)->minutes();
        $this->staffReplies();
        $this->assertTrue($this->held());
        $this->travel(1)->minutes();

        $reply = $this->groupSays(".Bot #{$id}");

        $this->assertStringContainsString('Dipulangkan kepada bot', $reply);
        $this->assertStringContainsString('Ali (hujung 6789)', $reply);
        $this->assertFalse($this->held());
        $this->assertSame(CsHandover::CLOSED_BY_STAFF, CsHandover::query()->sole()->closed_by, 'who answered it stays on record');
        $this->assertStringContainsString('memang dah dengan bot', $this->groupSays(".bot {$id}"));

        $this->travel(1)->minutes();
        $this->staffReplies();
        $this->assertTrue($this->held(), 'staff writing again take it again');
        $this->assertStringContainsString('Dipulangkan', $this->groupSays(".bot {$id}"));
        $this->assertFalse($this->held());
    }

    public function test_a_waiting_chat_can_be_given_back_and_an_old_number_reaches_the_newest_handover(): void
    {
        $this->group();
        $old = $this->open();
        $this->staffReplies();
        $this->travel(13)->hours();
        $new = $this->open();

        $this->assertStringContainsString('Dipulangkan', $this->groupSays(".bot {$old->id}"));

        $this->assertSame(CsHandover::CLOSED_RETURNED, $new->fresh()->closed_by);
        $this->assertNotNull($new->fresh()->returned_at);
        $this->assertNull($old->fresh()->returned_at);
    }

    public function test_a_staff_message_typed_before_the_return_but_stored_after_it_does_not_take_the_chat(): void
    {
        $this->open();
        $typedAt = now();
        $this->travel(5)->seconds();
        $this->assertTrue(app(CsHandovers::class)->giveBack(CsHandover::query()->sole()));

        app(CsMessageRecorder::class)->recordOutbound(self::CHAT, 'WA-LATE', 'text', 'done boss', $typedAt, CsMessage::SENDER_STAFF, null, CsMessage::SOURCE_WEBHOOK);

        $this->assertFalse($this->held());
    }

    public function test_giving_one_chat_back_leaves_the_others_with_staff(): void
    {
        $this->group();
        $id = $this->open()->id;
        $this->open('60111111111@c.us', ['customerName' => 'Abu']);
        $this->open('60122222222@c.us', ['customerName' => 'Chong']);
        $this->staffReplies();
        $this->staffReplies('60111111111@c.us');
        $this->travel(1)->minutes();

        $list = $this->groupSays('.senarai');
        $this->assertStringContainsString('Menunggu staff (1)', $list);
        $this->assertStringContainsString('Dengan staff, bot senyap (2)', $list);

        $this->groupSays(".bot {$id}");
        $list = $this->groupSays('.senarai');
        $this->assertStringContainsString('bot senyap (1)', $list);
        $this->assertStringContainsString('Abu', $list);
        $this->assertStringNotContainsString('Ali', $list);
    }

    public function test_the_group_answers_only_its_commands_and_only_in_the_linked_group(): void
    {
        $this->group();
        $id = $this->open()->id;

        $this->assertNull($this->groupSays('saya ambil'));
        $this->assertNull($this->groupSays('... kejap'));
        $this->assertStringContainsString('.senarai', $this->groupSays('.apa'));
        $this->assertStringContainsString('nombor serahan', $this->groupSays('.bot'));
        $this->assertStringContainsString('tak dijumpai', $this->groupSays('.bot 999'));

        $this->groupSays(".bot {$id}", 'lain@g.us');
        $this->assertSame(1, CsHandover::query()->open()->count(), 'another group has no say');
        $this->assertStringNotContainsString('Dipulangkan', (string) CustomerNotification::query()->latest('id')->value('message'));
    }

    public function test_chat_in_the_staff_group_is_not_offered_as_a_group_to_link(): void
    {
        config(['services.openwa.webhook_secret' => 's', 'services.openwa.session_id' => 'bot']);
        $this->group();
        $payload = json_encode(['event' => 'message.received', 'sessionId' => 'bot', 'data' => [
            'kind' => 'group', 'chatId' => 'staff@g.us', 'from' => 'staff@g.us', 'body' => 'saya ambil', 'id' => 'M1', 'fromMe' => false,
        ]]);
        $this->call('POST', '/api/webhooks/openwa', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_OPENWA_SIGNATURE' => 'sha256='.hash_hmac('sha256', $payload, 's')], $payload)->assertOk();

        $this->assertSame(0, WhatsAppPendingLink::query()->count());
    }

    public function test_closed_handovers_are_pruned_after_ninety_days(): void
    {
        $this->open();
        $this->staffReplies();
        $this->open('60111111111@c.us');
        $this->travel(91)->days();
        $this->artisan('cs:prune-messages')->assertSuccessful();

        $this->assertSame(1, CsHandover::query()->count(), 'an open one is never deleted unseen');
    }
}
