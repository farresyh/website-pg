<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Public, no-auth payment-method listing (ADR-011, same reasoning as
 * CatalogController/HeroSlideController) — ADR-022's newest addendum,
 * decision 5. Replaces storefront/src/lib/placeholder-data.ts's
 * hardcoded PLACEHOLDER_PAYMENT_CHANNELS, and is gateway-agnostic on
 * purpose: `gateway`/`method_key` never leave the backend, since which
 * processor handles a channel is an internal routing detail, not
 * something a customer chooses or needs to see.
 */
class PaymentMethodCatalogControllerTest extends TestCase
{
    use RefreshDatabase;

    private function make(array $overrides = []): PaymentMethod
    {
        return PaymentMethod::query()->create(array_merge([
            'channel_code' => 'AMBANK_FPX',
            'method_key' => 'ambank_fpx',
            'label' => 'AmBank',
            'category' => 'fpx',
            'gateway' => 'chip',
            'is_active' => true,
            'percentage_rate' => 0.0,
            'flat_fee_minor' => 210,
        ], $overrides));
    }

    public function test_index_lists_only_active_channels(): void
    {
        $this->make(['channel_code' => 'AMBANK_FPX', 'is_active' => true]);
        $this->make(['channel_code' => 'CIMB_FPX', 'method_key' => 'cimb_fpx', 'is_active' => false]);

        $response = $this->getJson('/api/catalog/payment-methods');

        $response->assertOk();
        $this->assertSame(['AMBANK_FPX'], collect($response->json())->pluck('channel_code')->all());
    }

    /** ADR-022 2026-12-11 PayLater addendum, decisions 9–11: the method's name, its group's label and its limit; never the gateway. */
    public function test_index_exposes_the_method_and_its_group_but_never_the_gateway(): void
    {
        $this->make(['method_key' => 'ambank_fpx', 'min_order_minor' => 2000]);

        $response = $this->getJson('/api/catalog/payment-methods');

        $response->assertOk();
        $this->assertSame([
            'channel_code' => 'AMBANK_FPX',
            'label' => 'AmBank',
            'category' => 'fpx',
            'category_label' => 'Online Banking (FPX)',
            'method_key' => 'ambank_fpx',
            'currency' => 'MYR',
            'min_order_minor' => 2000,
            'max_order_minor' => null,
            'fee' => ['percentage_rate' => 0, 'flat_fee_minor' => 210, 'min_fee_minor' => 0, 'bands' => []],
        ], $response->json()[0]);
    }

    /** ADR-154 2026-12-14 addendum, decision 4: one currency's methods, each with its fee shown at selection. */
    public function test_index_lists_one_currencys_methods_with_their_fee_and_limits(): void
    {
        $this->make();
        $this->make(['channel_code' => 'paynow_a', 'method_key' => 'paynow', 'category' => 'qr', 'label' => 'PayNow', 'currency' => 'SGD',
            'percentage_rate' => 0.9, 'flat_fee_minor' => 0, 'min_fee_minor' => 20, 'min_order_minor' => 50, 'max_order_minor' => 500000,
            'fee_bands' => [['from_minor' => 10000, 'percentage_rate' => 0.65, 'flat_fee_minor' => 30]]]);

        $this->assertSame(['AMBANK_FPX'], collect($this->getJson('/api/catalog/payment-methods')->json())->pluck('channel_code')->all());

        // ADR-154 2026-12-16 PR 7 addendum, point 5: the region picks the currency, not a query.
        $this->primaryAffiliate();
        $this->getJson('/api/catalog/payment-methods', ['X-Storefront-Region' => 'SG'])->assertNotFound()->assertJsonPath('code', 'unknown_storefront_region');
        Affiliate::primary()->update(['regions' => ['SG']]);

        $sgd = $this->getJson('/api/catalog/payment-methods?currency=MYR', ['X-Storefront-Region' => 'SG'])->assertOk()->json();
        $this->assertSame(['paynow_a'], array_column($sgd, 'channel_code'));
        $this->assertSame(['QR Payment', 500000, 20], [$sgd[0]['category_label'], $sgd[0]['max_order_minor'], $sgd[0]['fee']['min_fee_minor']]);
        $this->assertEquals([['from_minor' => 10000, 'percentage_rate' => 0.65, 'flat_fee_minor' => 30]], $sgd[0]['fee']['bands']);

        // A wallet top-up is Malaysia's whatever the region (decision 5).
        $this->assertSame(['MYR'], array_unique(array_column($this->getJson('/api/catalog/payment-methods?surface=reseller_topup', ['X-Storefront-Region' => 'SG'])->json(), 'currency')));
    }

    /** Decision 10: the checkout's group order comes from PaymentCategory, then the label. */
    public function test_index_orders_by_the_category_display_order_then_label(): void
    {
        $this->make(['channel_code' => 'PAYLATER', 'method_key' => 'grab_paylater', 'category' => 'paylater', 'label' => 'PayLater by Grab']);
        $this->make(['channel_code' => 'GRABPAY', 'method_key' => 'grabpay', 'category' => 'ewallet', 'label' => 'GrabPay']);
        $this->make(['channel_code' => 'BOOST', 'method_key' => 'boost', 'category' => 'ewallet', 'label' => 'Boost']);
        $this->make(['channel_code' => 'AMBANK_FPX', 'method_key' => 'ambank_fpx', 'category' => 'fpx', 'label' => 'AmBank']);

        $response = $this->getJson('/api/catalog/payment-methods');

        $response->assertOk();
        $this->assertSame(['AmBank', 'Boost', 'GrabPay', 'PayLater by Grab'], collect($response->json())->pluck('label')->all());
    }

    /**
     * The real invalidation path: an admin activating a channel via
     * Middleware\PaymentMethodController::updateStatus() must be
     * reflected here without waiting out the 60s TTL — same
     * invalidate-on-write discipline as GameController calling
     * CatalogController::forgetIndexCache().
     */
    public function test_index_invalidates_when_an_admin_activates_a_channel(): void
    {
        $paymentMethod = $this->make(['is_active' => false]);
        $this->getJson('/api/catalog/payment-methods')->assertJsonCount(0);

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->patchJson("/api/middleware/payment-methods/{$paymentMethod->id}/status", ['is_active' => true])
            ->assertOk();

        $this->getJson('/api/catalog/payment-methods')->assertJsonCount(1);
    }

    /** ADR-022 2026-12-04 addendum, decision 14: each surface lists only its own methods. */
    public function test_index_lists_the_methods_offered_on_the_asked_surface(): void
    {
        $this->make(['channel_code' => 'AMBANK_FPX', 'offered_storefront' => false]);
        $this->make(['channel_code' => 'TNG_A', 'method_key' => 'tng', 'category' => 'ewallet', 'offered_reseller_topup' => false]);

        $codes = fn (string $query) => collect($this->getJson('/api/catalog/payment-methods'.$query)->assertOk()->json())->pluck('channel_code')->all();

        $this->assertSame(['TNG_A'], $codes(''));
        $this->assertSame(['TNG_A'], $codes('?surface=storefront'));
        $this->assertSame(['AMBANK_FPX', 'TNG_A'], $codes('?surface=membership'));
        $this->assertSame(['AMBANK_FPX'], $codes('?surface=reseller_topup'));
        $this->getJson('/api/catalog/payment-methods?surface=bogus')->assertStatus(422);
    }

    public function test_index_invalidates_when_an_admin_changes_surfaces(): void
    {
        $paymentMethod = $this->make();
        $this->getJson('/api/catalog/payment-methods?surface=reseller_topup')->assertJsonCount(1);

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->patchJson("/api/middleware/payment-methods/{$paymentMethod->id}/surfaces", [
            'offered_storefront' => true, 'offered_membership' => true, 'offered_reseller_topup' => false,
        ])->assertOk()->assertJsonPath('offered_reseller_topup', false);

        $this->getJson('/api/catalog/payment-methods?surface=reseller_topup')->assertJsonCount(0);
        $this->getJson('/api/catalog/payment-methods')->assertJsonCount(1);
    }

    /**
     * Same real bug class as CatalogController's/HeroSlideController's
     * own regression tests: this app's `database` cache store
     * corrupts a raw Eloquent Collection/Model on the next read.
     */
    public function test_index_survives_a_real_database_cache_round_trip(): void
    {
        config(['cache.default' => 'database']);
        $this->make();

        $first = $this->getJson('/api/catalog/payment-methods');
        $first->assertOk();

        $cached = Cache::store('database')->get('catalog.public.payment_methods.storefront.MYR');
        $this->assertIsArray($cached);

        $second = $this->getJson('/api/catalog/payment-methods');
        $second->assertOk();
        $this->assertSame('AMBANK_FPX', $second->json()[0]['channel_code']);
    }
}
