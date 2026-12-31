<?php

namespace Tests\Feature\Tracking;

use App\Events\OrderStatusUpdated;
use App\Jobs\Tracking\DeliverTrackingEvent;
use App\Listeners\Tracking\DispatchTrackingPurchase;
use App\Models\Affiliate;
use App\Models\AffiliateSeoSettings;
use App\Models\Game;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use App\Models\TrackingDelivery;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Membership\MembershipSubscriptionService;
use App\Services\Order\DeliveryStatus;
use App\Services\Tracking\HashedContact;
use App\Services\Tracking\PurchaseEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\PromoCodeFixtures;
use Tests\TestCase;

/**
 * ADR-151 decisions 8–13: server-side purchase for owned brands, through the
 * `OrderStatusUpdated` seam (orders) and `completePaidAttempt` (membership),
 * once per subject and vendor, valued at what the customer paid.
 */
class ServerPurchaseTest extends TestCase
{
    use PromoCodeFixtures;
    use RefreshDatabase;

    private function configure(Affiliate $brand, array $secrets = ['ga4_api_secret' => 'ga-secret', 'meta_capi_token' => 'meta-token', 'tiktok_events_token' => 'tt-token']): void
    {
        AffiliateSeoSettings::query()->updateOrCreate(['affiliate_id' => $brand->id], ['ga_measurement_id' => 'G-OWNED1', 'fb_pixel_id' => '1234567890', 'tiktok_pixel_id' => 'CTTPIXEL1']);
        TrackingCredential::query()->updateOrCreate(['affiliate_id' => $brand->id], $secrets);
    }

    private function order(array $overrides = []): Order
    {
        $game = Game::query()->firstOrCreate(['slug' => 'mlbb-my'], ['name' => 'Mobile Legends Malaysia']);
        $package = Package::query()->create(['game_id' => $game->id, 'name' => '86 Diamonds', 'cost_price' => 450, 'standard_selling_price' => 500, 'markup_percent' => 10, 'is_active' => true]);

        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'game_id' => $game->id,
            'package_id' => $package->id,
            'order_number' => 'PG-'.Str::upper(Str::random(8)),
            'customer_email' => 'buyer@example.test',
            'customer_phone' => '0123456789',
            'player_id' => '123456',
            'cost_price' => 450, 'standard_selling_price' => 500, 'selling_price' => 530,
            'transaction_fee' => 100, 'final_amount' => 630,
            'platform_profit' => 80, 'affiliate_profit' => 0,
            'payment_status' => 'paid',
            'delivery_status' => DeliveryStatus::NotStarted->value,
        ], $overrides));
    }

    private function fire(Order $order): void
    {
        app(DispatchTrackingPurchase::class)->handle(new OrderStatusUpdated($order));
    }

    private function fakeVendors(): void
    {
        Http::fake([
            'www.google-analytics.com/*' => Http::response('', 204),
            'graph.facebook.com/*' => Http::response(['events_received' => 1]),
            'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK']),
        ]);
    }

    private function runDeliveries(): void
    {
        foreach (TrackingDelivery::query()->pluck('id') as $id) {
            app()->call([new DeliverTrackingEvent($id), 'handle']);
        }
    }

    public function test_a_paid_owned_brand_order_queues_one_purchase_per_configured_vendor(): void
    {
        Queue::fake();
        $this->configure($this->primaryAffiliate());
        $order = $this->order();

        $this->fire($order);

        $this->assertEqualsCanonicalizing(['ga4', 'meta', 'tiktok'], TrackingDelivery::query()->pluck('vendor')->all());
        Queue::assertPushed(DeliverTrackingEvent::class, 3);
        Queue::assertPushedOn('tracking', DeliverTrackingEvent::class);
    }

    public function test_the_listener_firing_again_never_sends_twice(): void
    {
        Queue::fake();
        $this->configure($this->primaryAffiliate());
        $order = $this->order();

        $this->fire($order);
        $order->update(['delivery_status' => DeliveryStatus::Delivered->value]);
        $this->fire($order->fresh());

        $this->assertSame(3, TrackingDelivery::query()->count());
        Queue::assertPushed(DeliverTrackingEvent::class, 3);
    }

    public function test_an_affiliate_a_test_order_a_wallet_order_and_an_unpaid_order_send_nothing(): void
    {
        Queue::fake();
        $this->configure($this->primaryAffiliate());
        $affiliate = Affiliate::query()->create(['business_name' => 'Third Party', 'markup_pct' => 5, 'status' => 'active', 'is_owned' => false]);
        $this->configure($affiliate);

        $this->fire($this->order(['affiliate_id' => $affiliate->id]));
        $this->fire($this->order(['is_test' => true]));
        $this->fire($this->order(['payment_status' => 'pending']));
        $reseller = Reseller::query()->create(['business_name' => 'Wallet', 'is_active' => true]);
        $this->fire($this->order(['wallet_reseller_id' => $reseller->id]));

        $this->assertSame(0, TrackingDelivery::query()->count());
    }

    public function test_only_vendors_with_both_the_id_and_the_secret_are_queued(): void
    {
        Queue::fake();
        $this->configure($this->primaryAffiliate(), ['ga4_api_secret' => 'ga-secret']);

        $this->fire($this->order());

        $this->assertSame(['ga4'], TrackingDelivery::query()->pluck('vendor')->all());
    }

    public function test_each_vendor_gets_the_paid_amount_the_order_number_and_the_context_but_no_cost_or_contact(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate());
        $promo = $this->promoCode('KLUQ');
        $order = $this->order(['promo_code_id' => $promo->id]);
        TrackingContext::query()->create([
            'subject_type' => 'order', 'subject_id' => $order->id,
            'ga_client_id' => '111.222', 'ga_session_id' => '1732869999', 'fbp' => 'fb.1.1.2', 'fbc' => 'fb.1.1.abc',
            'ttp' => 'ttp1', 'ttclid' => 'clk1', 'page_path' => '/order/mlbb-my', 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0 Test',
        ]);

        $this->fire($order);
        $this->runDeliveries();

        Http::assertSent(function (Request $r) use ($order) {
            if (! str_contains($r->url(), 'google-analytics.com/mp/collect')) {
                return false;
            }
            $params = $r['events'][0]['params'];

            return str_contains($r->url(), 'measurement_id=G-OWNED1') && $r['client_id'] === '111.222'
                && $params['transaction_id'] === $order->order_number && $params['value'] === 6.3 && $params['currency'] === 'MYR'
                && $params['coupon'] === 'KLUQ' && $params['session_id'] === '1732869999'
                && $params['items'][0]['item_id'] === 'mlbb-my:86 Diamonds' && $params['items'][0]['item_category'] === 'topup';
        });
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com') && str_contains($r->url(), '/1234567890/events')
            && ! str_contains($r->url(), 'access_token') && $r['access_token'] === 'meta-token'
            && $r['data'][0]['event_name'] === 'Purchase' && $r['data'][0]['event_id'] === $order->order_number
            && $r['data'][0]['user_data']['client_ip_address'] === '203.0.113.9' && $r['data'][0]['user_data']['fbp'] === 'fb.1.1.2'
            && $r['data'][0]['user_data']['fbc'] === 'fb.1.1.abc'
            && $r['data'][0]['custom_data']['value'] === 6.3 && str_ends_with($r['data'][0]['event_source_url'], '/order/mlbb-my'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'business-api.tiktok.com') && $r->hasHeader('Access-Token', 'tt-token')
            && $r['event_source_id'] === 'CTTPIXEL1' && $r['data'][0]['event'] === 'CompletePayment'
            && $r['data'][0]['event_id'] === $order->order_number && $r['data'][0]['user']['ttclid'] === 'clk1');

        Http::assertNotSent(function (Request $r) {
            $body = strtolower($r->body());

            return str_contains($body, 'cost') || str_contains($body, 'profit') || str_contains($body, 'buyer@example.test') || str_contains($body, '0123456789') || str_contains($body, '123456"');
        });
        $this->assertSame(3, TrackingDelivery::query()->where('status', TrackingDelivery::STATUS_SENT)->count());
    }

    /** @return array{email: string, digits: string, e164: string} */
    private function hashes(): array
    {
        return ['email' => hash('sha256', 'buyer@example.test'), 'digits' => hash('sha256', '60123456789'), 'e164' => hash('sha256', '+60123456789')];
    }

    /** @return array<string, array<string, mixed>> each vendor's payload, by vendor */
    private function sentPayloads(): array
    {
        $sent = [];
        foreach (Http::recorded() as [$request]) {
            $vendor = match (true) {
                str_contains($request->url(), 'graph.facebook.com') => 'meta',
                str_contains($request->url(), 'business-api.tiktok.com') => 'tiktok',
                default => 'ga4',
            };
            $sent[$vendor] = $request->data();
        }

        return $sent;
    }

    public function test_with_the_switch_on_meta_and_tiktok_get_the_hashed_contact_and_ga4_does_not(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate());
        TrackingCredential::query()->update(['hashed_contact_from' => now()->subMinute()]);

        $this->fire($this->order(['customer_email' => ' Buyer@Example.test ', 'customer_phone_msisdn' => '60123456789']));
        $this->runDeliveries();

        $sent = $this->sentPayloads();
        $hashes = $this->hashes();
        $this->assertSame([$hashes['email'], $hashes['digits']], [$sent['meta']['data'][0]['user_data']['em'], $sent['meta']['data'][0]['user_data']['ph']]);
        $this->assertSame([$hashes['email'], $hashes['e164']], [$sent['tiktok']['data'][0]['user']['email'], $sent['tiktok']['data'][0]['user']['phone']]);
        foreach ($hashes as $hash) {
            $this->assertStringNotContainsString($hash, (string) json_encode($sent['ga4']));
        }
        $all = strtolower((string) json_encode($sent));
        $this->assertStringNotContainsString('buyer@example.test', $all);
        $this->assertStringNotContainsString('123456789', $all);
    }

    public function test_no_hashed_contact_goes_with_the_switch_off_or_for_an_order_outside_malaysia(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate());
        $this->fire($this->order(['customer_phone_msisdn' => '60123456789']));
        $this->runDeliveries();
        $this->assertSame([], array_intersect_key((array) $this->sentPayloads()['meta']['data'][0]['user_data'], ['em' => 1, 'ph' => 1]));

        TrackingDelivery::query()->delete();
        TrackingCredential::query()->update(['hashed_contact_from' => now()->subMinute()]);
        $foreign = $this->order(['customer_phone_msisdn' => '6581234567']);
        $foreign->forceFill(['region' => 'SG'])->saveQuietly();
        $this->fire($foreign->fresh());
        $this->runDeliveries();

        $sent = $this->sentPayloads();
        $this->assertSame([], array_intersect_key((array) $sent['meta']['data'][0]['user_data'], ['em' => 1, 'ph' => 1]));
        $this->assertSame([], array_intersect_key((array) $sent['tiktok']['data'][0]['user'], ['email' => 1, 'phone' => 1]));
    }

    public function test_switching_it_off_covers_a_purchase_already_queued(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate());
        TrackingCredential::query()->update(['hashed_contact_from' => now()->subMinute()]);
        $this->fire($this->order(['customer_phone_msisdn' => '60123456789']));

        TrackingCredential::query()->update(['hashed_contact_from' => null]);
        $this->runDeliveries();

        $this->assertStringNotContainsString($this->hashes()['email'], (string) json_encode($this->sentPayloads()));
    }

    public function test_an_order_placed_before_the_switch_and_paid_after_it_sends_no_contact(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate());
        $order = $this->order(['customer_phone_msisdn' => '60123456789', 'payment_status' => 'pending']);
        $this->travel(5)->minutes();
        TrackingCredential::query()->update(['hashed_contact_from' => now()]);
        $order->forceFill(['payment_status' => 'paid', 'paid_at' => now()])->saveQuietly();

        $this->fire($order->fresh());
        $this->runDeliveries();

        $this->assertCount(3, $this->sentPayloads());
        $this->assertStringNotContainsString($this->hashes()['email'], (string) json_encode($this->sentPayloads()));
    }

    public function test_a_membership_purchase_sends_no_contact(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate());
        TrackingCredential::query()->update(['hashed_contact_from' => now()->subMinute()]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id, 'email' => 'buyer@example.test', 'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen, 'total_charged_sen' => $plan->fee_sen, 'channel_code' => 'fpx', 'gateway' => 'chip',
            'subscription_number' => 'MS-TRACK2', 'idempotency_key' => 'idem-track-2', 'payment_ref' => 'chip-track-2',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);

        app(MembershipSubscriptionService::class)->completePaidAttempt($attempt);
        $this->runDeliveries();

        $this->assertCount(3, $this->sentPayloads());
        $this->assertStringNotContainsString($this->hashes()['email'], (string) json_encode($this->sentPayloads()));
    }

    /** A failed send leaves neither the contact nor its hash in the row the alert reads. */
    public function test_a_failed_send_keeps_no_contact_in_its_error(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['error' => 'down'], 500)]);
        $this->configure($this->primaryAffiliate());
        TrackingCredential::query()->update(['hashed_contact_from' => now()->subMinute()]);
        $this->fire($this->order(['customer_phone_msisdn' => '60123456789']));

        foreach (TrackingDelivery::query()->pluck('id') as $id) {
            try {
                app()->call([new DeliverTrackingEvent($id), 'handle']);
            } catch (RuntimeException) {
            }
        }

        $errors = TrackingDelivery::query()->pluck('last_error')->implode(' ');
        $this->assertStringContainsString('500', $errors);
        foreach ([...$this->hashes(), 'buyer@example.test', '60123456789'] as $secret) {
            $this->assertStringNotContainsString($secret, $errors);
        }
    }

    public function test_an_order_without_a_canonical_phone_sends_the_email_alone(): void
    {
        $order = $this->order();
        $order->forceFill(['customer_phone_msisdn' => null])->saveQuietly();

        $contact = HashedContact::ofOrder($order->fresh(), new TrackingCredential(['hashed_contact_from' => now()->subMinute()]));

        $this->assertSame([$this->hashes()['email'], null, null], [$contact?->email, $contact?->phoneDigits, $contact?->phoneE164]);
    }

    public function test_the_hash_is_the_one_meta_publishes(): void
    {
        // Meta's customer information parameters page: John_Smith@gmail.com and (650)555-1212.
        $contact = HashedContact::ofOrder($this->order(['customer_email' => 'John_Smith@gmail.com', 'customer_phone_msisdn' => '16505551212']), new TrackingCredential(['hashed_contact_from' => now()->subMinute()]));

        $this->assertSame('62a14e44f765419d10fea99367361a727c12365e2520f32218d505ed9aa0f62f', $contact?->email);
        $this->assertSame('e323ec626319ca94ee8bff2e4c87cf613be6ea19919ed1364124e16807ab3176', $contact?->phoneDigits);
    }

    public function test_without_a_ga_client_id_the_purchase_still_goes_with_a_random_one(): void
    {
        Queue::fake();
        $this->fakeVendors();
        $this->configure($this->primaryAffiliate(), ['ga4_api_secret' => 'ga-secret']);

        $this->fire($this->order());
        $this->runDeliveries();

        Http::assertSent(fn (Request $r) => preg_match('/^\d+\.\d+$/', (string) $r['client_id']) === 1 && ! isset($r['events'][0]['params']['session_id']));
    }

    public function test_a_vendor_failure_is_retried_and_finally_marked_failed(): void
    {
        Queue::fake();
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40001, 'message' => 'Invalid access token'])]);
        $this->configure($this->primaryAffiliate(), ['tiktok_events_token' => 'expired']);
        $this->fire($this->order());
        $delivery = TrackingDelivery::query()->sole();

        try {
            app()->call([new DeliverTrackingEvent($delivery->id), 'handle']);
            $this->fail('expected the job to throw so the queue retries it');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Invalid access token', $e->getMessage());
        }

        $delivery->refresh();
        $this->assertSame(TrackingDelivery::STATUS_PENDING, $delivery->status);
        $this->assertSame(1, $delivery->attempts);

        (new DeliverTrackingEvent($delivery->id))->failed(new RuntimeException('final'));
        $this->assertSame(TrackingDelivery::STATUS_FAILED, $delivery->fresh()->status);
    }

    public function test_a_secret_removed_after_queueing_ends_the_delivery_without_sending(): void
    {
        Queue::fake();
        Http::fake();
        $this->configure($this->primaryAffiliate(), ['ga4_api_secret' => 'ga-secret']);
        $this->fire($this->order());
        TrackingCredential::query()->update(['ga4_api_secret' => null]);

        $this->runDeliveries();

        Http::assertNothingSent();
        $this->assertSame(TrackingDelivery::STATUS_FAILED, TrackingDelivery::query()->sole()->status);
    }

    public function test_a_paid_membership_sends_its_charged_total_once(): void
    {
        Queue::fake();
        $this->configure($this->primaryAffiliate(), ['ga4_api_secret' => 'ga-secret']);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id, 'email' => 'member@example.test', 'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen, 'total_charged_sen' => $plan->fee_sen + 100, 'channel_code' => 'fpx', 'gateway' => 'chip',
            'subscription_number' => 'MS-TRACK1', 'idempotency_key' => 'idem-track-1', 'payment_ref' => 'chip-track-1',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);

        app(MembershipSubscriptionService::class)->completePaidAttempt($attempt);
        app(MembershipSubscriptionService::class)->completePaidAttempt($attempt->fresh());

        $delivery = TrackingDelivery::query()->sole();
        $this->assertSame([PurchaseEvent::SUBJECT_MEMBERSHIP, $attempt->id, 'ga4'], [$delivery->subject_type, $delivery->subject_id, $delivery->vendor]);
        $event = PurchaseEvent::fromMembershipAttempt($attempt->fresh());
        $this->assertSame([$plan->fee_sen + 100, 'MS-TRACK1', 'membership'], [$event->value->minor, $event->ref, $event->kind]);
    }

    public function test_the_prune_keeps_30_days_of_context(): void
    {
        TrackingContext::query()->create(['subject_type' => 'order', 'subject_id' => 1, 'ip' => '203.0.113.1']);
        TrackingContext::query()->create(['subject_type' => 'order', 'subject_id' => 2, 'ip' => '203.0.113.2']);
        TrackingContext::query()->where('subject_id', 1)->update(['created_at' => now()->subDays(31)]);

        $this->artisan('app:prune-tracking-contexts')->assertSuccessful();

        $this->assertSame([2], TrackingContext::query()->pluck('subject_id')->all());
    }

    public function test_the_daily_alert_emails_only_when_a_delivery_failed(): void
    {
        $this->mock(BackupFailureAlerter::class, function ($mock) {
            $mock->shouldReceive('alert')->once()->withArgs(fn ($context, $message, $area) => $area === 'Tracking' && str_contains($message, 'meta: 1 failed'));
        });

        $this->artisan('app:alert-tracking-failures')->assertSuccessful();
        TrackingDelivery::query()->create(['subject_type' => 'order', 'subject_id' => 1, 'affiliate_id' => $this->primaryAffiliate()->id, 'vendor' => 'meta', 'event' => 'purchase', 'status' => TrackingDelivery::STATUS_FAILED, 'last_error' => 'token expired']);
        $this->artisan('app:alert-tracking-failures')->assertSuccessful();
    }
}
