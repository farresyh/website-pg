<?php

namespace Tests\Feature\NightMarket;

use App\Jobs\SendNightMarketOpenEmailJob;
use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateDomain;
use App\Models\CustomerNotification;
use App\Models\MessageSubscription;
use App\Models\PlatformSettings;
use App\Models\WhatsappContact;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Mail\TransactionalMailer;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Notification\CustomerNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-141 decision 26 (item 187 PR 4b): "tell me when it opens" — the email
 * switch on the page, the WhatsApp keyword the customer sends first, STOP,
 * the Friday 20:00 message, and the email's unsubscribe link.
 */
class NightMarketAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '60123456789';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openwa.webhook_secret' => 'test-secret',
            'services.openwa.session_id' => 'bot-session',
            'services.openwa.cs_session_id' => 'cs-session',
            'services.openwa.cs_api_key' => 'cs-key',
            'services.storefront.primary_hosts' => ['pekangame.space'],
            'services.resend.api_key' => 're_test_key',
            'services.resend.base_url' => 'http://mail.test',
        ]);
        Http::fake(['mail.test/*' => Http::response(['success' => true])]);
        Queue::fake();
        AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true, 'night_market_enabled' => true]);
        $this->primaryAffiliate()->update(['is_owned' => true, 'night_market_enabled' => true]);

        // Tuesday: Night Market is closed, which must not stop an early opt-in.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));
    }

    private function token(string $email = 'buyer@example.com'): array
    {
        return ['Authorization' => 'Bearer '.app(MembershipSessionTokenService::class)->issue($this->primaryAffiliate()->id, $email)];
    }

    /** `$from` is a phone, or a privacy-id chat (`…@lid`) with `$senderPhone` when WhatsApp gives it. */
    private function inbound(string $body, string $from = self::PHONE, ?string $senderPhone = null): void
    {
        $data = ['kind' => 'individual', 'from' => str_contains($from, '@') ? $from : $from.'@c.us', 'body' => $body, 'id' => (string) Str::uuid(), 'fromMe' => false];
        if ($senderPhone !== null) {
            $data['senderPhone'] = $senderPhone;
        }
        $payload = json_encode(['event' => 'message.received', 'sessionId' => 'cs-session', 'data' => $data]);

        $this->call('POST', '/api/webhooks/openwa', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_OPENWA_SIGNATURE' => 'sha256='.hash_hmac('sha256', $payload, 'test-secret'),
        ], $payload)->assertOk();
    }

    public function test_a_verified_email_turns_the_friday_email_on_and_off_even_while_closed(): void
    {
        $this->getJson('/api/night-market/alerts', $this->token())->assertOk()->assertJson(['email' => false]);
        $this->putJson('/api/night-market/alerts', ['email' => true], $this->token('Buyer@Example.com'))->assertOk()->assertJson(['email' => true]);

        $alert = MessageSubscription::query()->sole();
        $this->assertSame('buyer@example.com', $alert->address);
        $this->assertSame(MessageSubscription::SOURCE_PAGE, $alert->source);
        $this->assertNotNull($alert->opted_in_at);

        $this->putJson('/api/night-market/alerts', ['email' => false], $this->token())->assertOk()->assertJson(['email' => false]);
        $this->assertNotNull($alert->fresh()->opted_out_at);
    }

    public function test_the_email_switch_needs_a_token_for_this_brand_and_night_market_on(): void
    {
        $this->putJson('/api/night-market/alerts', ['email' => true])->assertUnauthorized();
        $this->putJson('/api/night-market/alerts', ['email' => 'yes'], $this->token())->assertUnprocessable();

        PlatformSettings::current()->update(['night_market_enabled' => false]);
        $this->putJson('/api/night-market/alerts', ['email' => true], $this->token())->assertForbidden();
        $this->assertSame(0, MessageSubscription::query()->count());
    }

    public function test_the_whatsapp_keyword_opts_the_sender_in_for_the_brand_it_names_and_replies(): void
    {
        $this->inbound('NIGHT MARKET ON pekangame.space');

        $alert = MessageSubscription::query()->sole();
        $this->assertSame(MessageSubscription::CHANNEL_WHATSAPP, $alert->channel);
        $this->assertNull($alert->address);
        $this->assertSame(self::PHONE, $alert->whatsappContact->phone);
        $this->assertSame($this->primaryAffiliate()->id, $alert->affiliate_id);
        $this->assertSame(MessageSubscription::SOURCE_MESSAGE, $alert->source);
        // The customer wrote first: a known contact, and a reply (not a cold message).
        $this->assertTrue(WhatsappContact::knows(self::PHONE, null));
        $reply = CustomerNotification::query()->where('event', 'nm_opt_in')->sole();
        $this->assertStringContainsString("You're on the list", $reply->message);
    }

    public function test_the_keyword_on_an_owned_custom_domain_opts_in_for_that_brand(): void
    {
        $ohaha = Affiliate::query()->create(['business_name' => 'Ohaha', 'email' => 'o@x.test', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true, 'night_market_enabled' => true]);
        AffiliateDomain::query()->create(['affiliate_id' => $ohaha->id, 'hostname' => 'ohahastore.com', 'status' => AffiliateDomainStatus::Active, 'is_primary' => true]);

        $this->inbound('night market on ohahastore.com');
        // A scheme, port or path in the typed text still names the brand.
        $this->inbound('NIGHT MARKET ON https://ohahastore.com:443/night-market', '60198765432');

        $this->assertSame([$ohaha->id, $ohaha->id], MessageSubscription::query()->pluck('affiliate_id')->all());
    }

    public function test_an_unknown_host_or_a_brand_without_night_market_records_nothing_and_says_so_once_a_day(): void
    {
        $this->inbound('NIGHT MARKET ON example.com');
        $this->inbound('NIGHT MARKET ON');

        $this->primaryAffiliate()->update(['night_market_enabled' => false]);
        $this->inbound('NIGHT MARKET ON pekangame.space');

        $this->assertSame(0, MessageSubscription::query()->count());
        $this->assertSame(0, CustomerNotification::query()->where('event', 'nm_opt_in')->count());
        // ADR-068 2026-11-29 addendum, decision 5: one short reply per sender per day, not one per message.
        $this->assertSame("We couldn't turn this on. Please tap the WhatsApp button on the Night Market page again.", CustomerNotification::query()->where('event', 'opt_in_invalid')->sole()->message);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->inbound('NIGHT MARKET ON pekangame.space');
        $this->assertStringStartsWith('*PekanGame*: ', CustomerNotification::query()->where('event', 'opt_in_invalid')->latest('id')->first()->message);
        $this->assertSame(2, CustomerNotification::query()->where('event', 'opt_in_invalid')->count());
    }

    public function test_a_host_with_pg_in_it_is_an_opt_in_not_an_order_lookup(): void
    {
        $this->inbound('NIGHT MARKET ON pg-abcdef12.com');

        $this->assertSame(0, CustomerNotification::query()->where('event', 'order_not_found')->count());
        $this->assertSame(1, CustomerNotification::query()->where('event', 'opt_in_invalid')->count());
    }

    public function test_a_plain_support_chat_is_still_not_an_opt_in(): void
    {
        $this->inbound('hi, when does night market open?');

        $this->assertFalse(WhatsappContact::knows(self::PHONE, null));
        $this->assertSame(0, CustomerNotification::query()->count());
    }

    public function test_stop_reaches_an_opt_in_made_from_a_hidden_chat_once_the_phone_is_known(): void
    {
        // Opted in while WhatsApp hid the number; a later message carried both.
        $this->inbound('NIGHT MARKET ON pekangame.space', '123456789012345@lid');
        $this->inbound('PG-NOSUCH01', '123456789012345@lid', self::PHONE);

        $this->inbound('STOP');

        $this->assertNotNull(MessageSubscription::query()->sole()->opted_out_at);
    }

    public function test_a_friday_message_queued_before_a_stop_is_not_sent(): void
    {
        $this->inbound('NIGHT MARKET ON pekangame.space');
        $this->travelTo(CarbonImmutable::parse('2026-12-04 20:00:00', 'Asia/Kuala_Lumpur'));
        $this->artisan('app:night-market-open-notify')->assertSuccessful();
        $open = CustomerNotification::query()->where('event', 'nm_open')->sole();
        $service = app(CustomerNotificationService::class);
        $this->assertSame($open->message, $service->prepare($open));

        $this->inbound('STOP');

        $this->assertNull($service->prepare($open->fresh()));
    }

    public function test_a_contact_merge_carries_its_opt_ins_and_a_stop_on_either_wins(): void
    {
        $phoneRow = WhatsappContact::query()->create(['phone' => self::PHONE, 'opted_in_at' => now(), 'opt_in_source' => 'message']);
        $chatRow = WhatsappContact::query()->create(['chat_id' => '99@lid', 'opted_in_at' => now(), 'opt_in_source' => 'message']);
        $make = fn (WhatsappContact $c, ?string $out) => MessageSubscription::query()->create([
            'purpose' => MessageSubscription::PURPOSE_NIGHT_MARKET, 'affiliate_id' => $this->primaryAffiliate()->id, 'channel' => 'whatsapp',
            'whatsapp_contact_id' => $c->id, 'subject_id' => 0, 'source' => 'message', 'opted_in_at' => now(), 'opted_out_at' => $out,
        ]);
        $make($phoneRow, null);
        $make($chatRow, now()->toDateTimeString());

        MessageSubscription::moveToContact([$chatRow->id], $phoneRow->id);

        $kept = MessageSubscription::query()->sole();
        $this->assertSame($phoneRow->id, $kept->whatsapp_contact_id);
        $this->assertNotNull($kept->opted_out_at);
    }

    public function test_stop_ends_night_market_messages_and_start_does_not_restart_them(): void
    {
        $this->inbound('NIGHT MARKET ON pekangame.space');
        $this->inbound('STOP');
        $this->assertNotNull(MessageSubscription::query()->sole()->opted_out_at);

        $this->inbound('START');
        $this->assertNotNull(MessageSubscription::query()->sole()->opted_out_at);
    }

    public function test_friday_8pm_tells_every_opted_in_customer_once(): void
    {
        $this->putJson('/api/night-market/alerts', ['email' => true], $this->token())->assertOk();
        $this->inbound('NIGHT MARKET ON pekangame.space');
        $this->putJson('/api/night-market/alerts', ['email' => true], $this->token('gone@example.com'))->assertOk();
        $this->putJson('/api/night-market/alerts', ['email' => false], $this->token('gone@example.com'))->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 20:00:00', 'Asia/Kuala_Lumpur'));
        $this->artisan('app:night-market-open-notify')->assertSuccessful();
        $this->artisan('app:night-market-open-notify')->assertSuccessful();

        Queue::assertPushed(SendNightMarketOpenEmailJob::class, fn ($job) => $job->week === '2026-12-04');
        $open = CustomerNotification::query()->where('event', 'nm_open')->sole();
        $this->assertSame(self::PHONE, $open->phone);
        $this->assertStringContainsString('Night Market is open', $open->message);
        $this->assertStringContainsString('/night-market', $open->message);
    }

    public function test_the_email_goes_once_a_week_with_an_unsubscribe_link_that_works(): void
    {
        $this->putJson('/api/night-market/alerts', ['email' => true], $this->token())->assertOk();
        $alert = MessageSubscription::query()->sole();

        (new SendNightMarketOpenEmailJob($alert->id, '2026-12-04'))->handle(app(TransactionalMailer::class));
        (new SendNightMarketOpenEmailJob($alert->id, '2026-12-04'))->handle(app(TransactionalMailer::class));

        Http::assertSentCount(1);
        $sent = Http::recorded()[0][0];
        $this->assertSame(['buyer@example.com'], $sent['to']);
        $this->assertSame('Night Market is open on PekanGame', $sent['subject']);
        $this->assertStringContainsString('/night-market/unsubscribe/', $sent['html']);

        $this->get("/night-market/unsubscribe/{$alert->id}")->assertForbidden();
        $this->get(URL::signedRoute('night-market.unsubscribe', ['alert' => $alert->id]))->assertOk()->assertSee("You're unsubscribed", false);
        $this->assertNotNull($alert->fresh()->opted_out_at);
    }

    public function test_outside_the_window_the_command_sends_nothing(): void
    {
        $this->putJson('/api/night-market/alerts', ['email' => true], $this->token())->assertOk();

        $this->artisan('app:night-market-open-notify')->assertSuccessful();

        Queue::assertNothingPushed();
    }
}
