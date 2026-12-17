<?php

namespace Tests\Feature\Membership;

use App\Jobs\SendMembershipReminderJob;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateDomain;
use App\Models\CustomerNotification;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipPlanPrice;
use App\Models\MembershipReminder;
use App\Models\MessageSubscription;
use App\Models\PlatformSettings;
use App\Models\WhatsappContact;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Mail\TransactionalMailer;
use App\Services\Membership\MembershipReminderService;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Membership\MembershipWhatsAppReminders;
use App\Services\Notification\CustomerNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-068 2026-11-29 addendum (PRD §16 item 85): the member opts in by
 * sending "MEMBER REMIND ON <host> <code>"; one WhatsApp reminder from the
 * day before the end, re-checked at send time; one number per membership.
 */
class MembershipWhatsAppReminderTest extends TestCase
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
            'services.openwa.cs_phone' => '+60 11-1234 5150',
            'services.storefront.primary_hosts' => ['pekangame.space'],
            'services.storefront.url' => 'https://pekangame.com',
            'services.resend.api_key' => 're_test_key',
            'services.resend.base_url' => 'http://mail.test',
        ]);
        Http::fake(['mail.test/*' => Http::response(['success' => true])]);
        Queue::fake();
        AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true, 'membership_enabled' => true, 'membership_whatsapp_reminders_enabled' => true]);
        $this->primaryAffiliate()->update(['membership_enabled' => true]);

        $this->travelToMyt('2026-12-01 09:00');
    }

    private function travelToMyt(string $myt): void
    {
        $this->travelTo(Carbon::parse($myt, 'Asia/Kuala_Lumpur'));
    }

    /** Ends 2026-12-10 18:00 Malaysia (10:00 UTC), unless told otherwise. */
    private function member(string $expiresAtUtc = '2026-12-10 10:00:00', ?Affiliate $brand = null, string $email = 'member@example.com'): Membership
    {
        $plan = MembershipPlan::query()->where('name', 'Tier 1')->firstOrFail();

        return Membership::query()->create([
            'affiliate_id' => ($brand ?? $this->primaryAffiliate())->id,
            'email' => $email,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => $plan->quota_sen,
            'expires_at' => Carbon::parse($expiresAtUtc, 'UTC'),
            'whatsapp_opt_in_code' => Membership::newOptInCode(),
        ]);
    }

    private function inbound(string $body, string $from = self::PHONE): void
    {
        $payload = json_encode(['event' => 'message.received', 'sessionId' => 'cs-session', 'data' => [
            'kind' => 'individual', 'from' => $from.'@c.us', 'body' => $body, 'id' => (string) Str::uuid(), 'fromMe' => false,
        ]]);

        $this->call('POST', '/api/webhooks/openwa', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_OPENWA_SIGNATURE' => 'sha256='.hash_hmac('sha256', $payload, 'test-secret'),
        ], $payload)->assertOk();
    }

    private function optIn(Membership $membership, string $host = 'pekangame.com', string $from = self::PHONE): void
    {
        $this->inbound("MEMBER REMIND ON {$host} {$membership->fresh()->whatsapp_opt_in_code}", $from);
    }

    private function notifications(string $event)
    {
        return CustomerNotification::query()->where('event', $event)->orderBy('id')->get();
    }

    public function test_the_member_opts_in_by_message_and_the_code_changes(): void
    {
        $membership = $this->member();
        $code = $membership->whatsapp_opt_in_code;

        $this->inbound("member remind on https://pekangame.com/membership {$code}");

        $subscription = MessageSubscription::query()->sole();
        $this->assertSame(MessageSubscription::PURPOSE_MEMBERSHIP_REMINDER, $subscription->purpose);
        $this->assertSame($membership->id, $subscription->subject_id);
        $this->assertSame(self::PHONE, $subscription->whatsappContact->phone);
        // A new sender is opted in for receipts too (decision 2).
        $this->assertTrue(WhatsappContact::receivesReceipts(self::PHONE, null));
        // A forwarded email's code no longer works.
        $this->assertNotSame($code, $membership->fresh()->whatsapp_opt_in_code);
        $this->assertSame(
            "*PekanGame*: Done. We'll remind you here on Wed, Dec 9, 2026, the day before your Tier 1 membership ends.\n\n".CustomerNotificationService::STOP_FOOTER,
            $this->notifications('membership_opt_in')->sole()->message,
        );

        $this->inbound("MEMBER REMIND ON pekangame.com {$code}", '60198765432');
        $this->assertSame(1, MessageSubscription::query()->count());
    }

    public function test_a_wrong_code_another_stores_host_an_ended_membership_or_the_switch_off_records_nothing(): void
    {
        $membership = $this->member();
        $ohaha = Affiliate::query()->create(['business_name' => 'Ohaha', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true, 'membership_enabled' => true]);
        AffiliateDomain::query()->create(['affiliate_id' => $ohaha->id, 'hostname' => 'ohahastore.com', 'status' => AffiliateDomainStatus::Active, 'is_primary' => true]);

        $this->inbound('MEMBER REMIND ON pekangame.com M-WRONG1');
        $this->optIn($membership, 'ohahastore.com', '60100000001');
        $this->inbound('MEMBER REMIND ON pekangame.com', '60100000002');

        PlatformSettings::current()->update(['membership_whatsapp_reminders_enabled' => false]);
        $this->optIn($membership, from: '60100000003');
        PlatformSettings::current()->update(['membership_whatsapp_reminders_enabled' => true]);

        $membership->update(['expires_at' => now()->subMinute()]);
        $this->optIn($membership, from: '60100000004');

        $this->assertSame(0, MessageSubscription::query()->count());
        $this->assertCount(5, $this->notifications('opt_in_invalid'));
        $this->assertStringContainsString('on your membership page again', $this->notifications('opt_in_invalid')->first()->message);
        $this->assertStringStartsWith('*Ohaha*: ', $this->notifications('opt_in_invalid')[1]->message);
    }

    public function test_a_second_number_replaces_the_first(): void
    {
        $membership = $this->member();
        $this->optIn($membership);
        $this->optIn($membership, from: '60198765432');

        $active = MessageSubscription::query()->active()->sole();
        $this->assertSame('60198765432', $active->whatsappContact->phone);
        $this->assertSame(2, MessageSubscription::query()->count());
    }

    public function test_one_reminder_from_the_day_before_the_end_to_opted_in_members_only(): void
    {
        $optedIn = $this->member();
        $this->member(email: 'quiet@example.com');
        $this->optIn($optedIn);

        // H-3 (7 Dec): the email's day, not WhatsApp's.
        $this->travelToMyt('2026-12-07 10:00');
        $this->artisan('app:send-membership-reminders')->assertSuccessful();
        $this->assertCount(0, $this->notifications('membership_final'));

        $this->travelToMyt('2026-12-09 10:00');
        $this->artisan('app:send-membership-reminders')->assertSuccessful();
        $this->artisan('app:send-membership-reminders')->assertSuccessful();

        $final = $this->notifications('membership_final')->sole();
        $this->assertSame(self::PHONE, $final->phone);
        $this->assertSame(
            '*PekanGame*: Your Tier 1 membership ends on Thu, Dec 10, 2026. Renew for RM'.number_format($optedIn->membershipPlan->fee_sen / 100, 2)
                ." to keep your member prices: https://pekangame.com/membership\n\n".CustomerNotificationService::STOP_FOOTER,
            $final->message,
        );

        // Past the end, never (the H+1 email covers it).
        $this->travelToMyt('2026-12-11 10:00');
        $this->artisan('app:send-membership-reminders')->assertSuccessful();
        $this->assertCount(1, $this->notifications('membership_final'));
    }

    public function test_a_renewal_a_stop_or_the_switch_off_after_queueing_drops_the_message(): void
    {
        $membership = $this->member();
        $this->optIn($membership);
        $this->travelToMyt('2026-12-09 10:00');
        $this->artisan('app:send-membership-reminders')->assertSuccessful();
        $final = $this->notifications('membership_final')->sole();
        $service = app(CustomerNotificationService::class);

        $this->assertSame($final->message, $service->prepare($final));

        PlatformSettings::current()->update(['membership_whatsapp_reminders_enabled' => false]);
        $this->assertNull($service->prepare($final));
        PlatformSettings::current()->update(['membership_whatsapp_reminders_enabled' => true]);

        $membership->update(['expires_at' => $membership->expires_at->addDays(30)]);
        $this->assertNull($service->prepare($final));
        $membership->update(['expires_at' => $membership->expires_at->subDays(30)]);
        $this->assertSame($final->message, $service->prepare($final));

        $this->inbound('STOP');
        $this->assertNull($service->prepare($final->fresh()));
    }

    public function test_an_opt_in_on_the_last_day_says_this_period_is_too_soon(): void
    {
        $membership = $this->member();
        $this->travelToMyt('2026-12-09 12:00');

        $this->optIn($membership);

        $this->assertStringContainsString('from your next renewal on. This one ends on Thu, Dec 10, 2026.', $this->notifications('membership_opt_in')->sole()->message);
    }

    public function test_the_dashboard_offers_the_code_only_while_an_opt_in_is_possible_and_not_on(): void
    {
        $membership = $this->member();
        $token = ['Authorization' => 'Bearer '.app(MembershipSessionTokenService::class)->issue($this->primaryAffiliate()->id, 'member@example.com')];

        $this->getJson('/api/membership/me', $token)->assertOk()
            ->assertJsonPath('membership.whatsapp_reminder', ['available' => true, 'on' => false, 'opt_in_code' => $membership->whatsapp_opt_in_code]);

        $this->optIn($membership);
        $this->getJson('/api/membership/me', $token)->assertOk()
            ->assertJsonPath('membership.whatsapp_reminder', ['available' => true, 'on' => true, 'opt_in_code' => null]);

        PlatformSettings::current()->update(['membership_whatsapp_reminders_enabled' => false]);
        $this->getJson('/api/membership/me', $token)->assertOk()
            ->assertJsonPath('membership.whatsapp_reminder', ['available' => false, 'on' => false, 'opt_in_code' => null]);
    }

    /** ADR-154 2026-12-17 pre-launch addendum, point 5: a foreign member's renewal links open their own region's page. */
    public function test_a_foreign_members_renewal_links_open_their_regions_membership_page(): void
    {
        $membership = $this->member();
        MembershipPlanPrice::query()->create(['membership_plan_id' => $membership->membership_plan_id, 'currency' => 'SGD', 'fee_minor' => 1990, 'quota_minor' => 60500]);
        $membership->update(['region' => 'SG']);
        $this->optIn($membership);

        $this->travelToMyt('2026-12-07 10:00');
        $reminder = MembershipReminder::query()->create(['membership_id' => $membership->id, 'kind' => 'before', 'expires_at' => $membership->expires_at, 'status' => 'queued']);
        (new SendMembershipReminderJob($reminder->id))->handle(app(TransactionalMailer::class), app(MembershipReminderService::class));
        $this->assertStringContainsString('https://pekangame.com/sg/membership', Http::recorded()[0][0]['html']);

        $this->travelToMyt('2026-12-09 10:00');
        $this->artisan('app:send-membership-reminders')->assertSuccessful();
        $this->assertStringContainsString('Renew for S$19.90 to keep your member prices: https://pekangame.com/sg/membership', $this->notifications('membership_final')->sole()->message);
    }

    public function test_the_h3_email_carries_the_opt_in_button_until_the_member_opts_in(): void
    {
        $membership = $this->member();
        $this->travelToMyt('2026-12-07 10:00');
        $reminder = MembershipReminder::query()->create(['membership_id' => $membership->id, 'kind' => 'before', 'expires_at' => $membership->expires_at, 'status' => 'queued']);

        (new SendMembershipReminderJob($reminder->id))->handle(app(TransactionalMailer::class), app(MembershipReminderService::class));

        $body = Http::recorded()[0][0]['html'];
        $this->assertStringContainsString('Remind me on WhatsApp', $body);
        $this->assertStringContainsString('https://wa.me/601112345150?text=MEMBER%20REMIND%20ON%20pekangame.com%20'.$membership->whatsapp_opt_in_code, $body);

        $this->optIn($membership);
        $this->assertSame([], app(MembershipWhatsAppReminders::class)->optInFor($membership->fresh(), true));
    }

    public function test_the_admin_sees_the_state_and_one_history_across_channels(): void
    {
        $membership = $this->member();
        $this->optIn($membership);
        MembershipReminder::query()->create(['membership_id' => $membership->id, 'kind' => 'before', 'expires_at' => $membership->expires_at, 'status' => 'sent', 'sent_at' => now()]);
        $this->travelToMyt('2026-12-09 10:00');
        $this->artisan('app:send-membership-reminders')->assertSuccessful();
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->getJson('/api/memberships')->assertOk()->assertJsonPath('data.0.whatsapp_reminder', 'on');

        $show = $this->getJson("/api/memberships/{$membership->id}")->assertOk();
        $show->assertJsonPath('member.whatsapp_reminder', 'on');
        $this->assertSame(['whatsapp', 'email'], array_column($show->json('reminders'), 'channel'));
        $this->assertSame('final', $show->json('reminders.0.kind'));
        $this->assertSame($membership->expires_at->toIso8601String(), $show->json('reminders.0.period_ends_at'));

        $this->inbound('STOP');
        $this->getJson("/api/memberships/{$membership->id}")->assertJsonPath('member.whatsapp_reminder', 'stopped');
    }

    public function test_existing_members_get_a_code_from_the_migration(): void
    {
        $migration = require database_path('migrations/2026_11_30_110000_add_whatsapp_reminder_opt_in_to_memberships.php');
        $migration->down();
        foreach (['a@example.com', 'b@example.com'] as $email) {
            DB::table('memberships')->insert([
                'affiliate_id' => $this->primaryAffiliate()->id, 'email' => $email, 'membership_plan_id' => MembershipPlan::query()->value('id'),
                'status' => 'active', 'cycle_started_at' => now(), 'quota_remaining_minor' => 0, 'expires_at' => now()->addDays(5),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration->up();

        $codes = DB::table('memberships')->pluck('whatsapp_opt_in_code');
        $this->assertCount(2, $codes->filter(fn ($code) => preg_match('/^M-[A-HJ-NP-Z2-9]{6}$/', (string) $code) === 1)->unique());
        $this->assertFalse((bool) PlatformSettings::current()->fresh()->membership_whatsapp_reminders_enabled);
    }
}
