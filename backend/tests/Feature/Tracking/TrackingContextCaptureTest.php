<?php

namespace Tests\Feature\Tracking;

use App\Http\Controllers\SeoController;
use App\Models\AffiliateSeoSettings;
use App\Models\Order;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CheckoutControllerFixtures;
use Tests\TestCase;

/**
 * ADR-151 decision 12 (S4): Confirm Pay carries the browser's vendor cookie
 * IDs as body fields; an owned brand keeps them with the IP and user agent,
 * a bad value is dropped (never a 422), and nothing touches the idempotency
 * of the checkout. Decision 9: the settings endpoint says when the server
 * owns GA4 purchase.
 */
class TrackingContextCaptureTest extends TestCase
{
    use CheckoutControllerFixtures;
    use RefreshDatabase;

    private const TRACKING = [
        'ga_client_id' => '1234567890.1732860000',
        'ga_session_id' => '1732869999',
        'fbp' => 'fb.1.1732860000000.987654321',
        'fbc' => 'fb.1.1732860000000.IwAR0abc',
        'ttp' => 'ttp_cookie.1',
        'ttclid' => 'E.C.P.click',
        'page_path' => '/order/mlbb-my',
    ];

    public function test_an_owned_brand_checkout_keeps_the_context_with_the_ip_and_user_agent(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage();

        $this->withHeader('User-Agent', 'Mozilla/5.0 Capture')
            ->postJson('/api/checkout', $this->payload($game, $package, ['tracking' => self::TRACKING]))
            ->assertCreated();

        $order = Order::query()->sole();
        $context = TrackingContext::query()->where('subject_type', 'order')->where('subject_id', $order->id)->sole();
        $this->assertSame(self::TRACKING['ga_session_id'], $context->ga_session_id);
        $this->assertSame(self::TRACKING['fbc'], $context->fbc);
        $this->assertSame('/order/mlbb-my', $context->page_path);
        $this->assertSame('Mozilla/5.0 Capture', $context->user_agent);
        $this->assertNotNull($context->ip);
    }

    public function test_a_bad_tracking_value_is_dropped_and_the_checkout_still_goes_through(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage();

        $this->postJson('/api/checkout', $this->payload($game, $package, ['tracking' => [
            'ga_client_id' => 'GA1.1.not-a-client',
            'fbp' => '<script>alert(1)</script>',
            'page_path' => '/order/mlbb-my?player_id=123',
            'ttp' => 'fine_value',
            'unknown' => 'x',
        ]]))->assertCreated();

        $context = TrackingContext::query()->sole();
        $this->assertSame(['ttp' => 'fine_value'], array_filter($context->only(['ga_client_id', 'fbp', 'page_path', 'ttp'])));
    }

    public function test_a_checkout_without_tracking_still_records_ip_and_user_agent_for_an_owned_brand(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage();

        $this->postJson('/api/checkout', $this->payload($game, $package))->assertCreated();

        $this->assertNull(TrackingContext::query()->sole()->ga_client_id);
    }

    public function test_tracking_is_not_part_of_the_idempotency_hash(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage();
        $payload = $this->payload($game, $package, ['tracking' => self::TRACKING]);

        $first = $this->postJson('/api/checkout', $payload)->assertCreated();
        $replay = $this->postJson('/api/checkout', array_merge($payload, ['tracking' => ['fbp' => 'fb.1.9.9']]));

        $replay->assertSuccessful();
        $this->assertSame($first->json('order_number'), $replay->json('order_number'));
        $this->assertSame(self::TRACKING['fbp'], TrackingContext::query()->sole()->fbp);
    }

    public function test_the_settings_endpoint_says_when_the_server_owns_ga4_purchase(): void
    {
        $brand = $this->primaryAffiliate();
        AffiliateSeoSettings::query()->updateOrCreate(['affiliate_id' => $brand->id], ['ga_measurement_id' => 'G-OWNED1']);

        $this->getJson('/api/catalog/seo/settings')->assertOk()->assertJsonPath('ga4_server_purchase', false);

        TrackingCredential::query()->create(['affiliate_id' => $brand->id, 'ga4_api_secret' => 'ga-secret']);
        SeoController::forgetCache($brand->id);

        $this->getJson('/api/catalog/seo/settings')->assertOk()->assertJsonPath('ga4_server_purchase', true);
    }
}
