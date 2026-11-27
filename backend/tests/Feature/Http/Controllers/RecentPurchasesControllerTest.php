<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\Reseller;
use App\Models\Supplier;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-141 decision 34 (2026-11-27 addendum): the storefront's recent-purchases
 * ticker shows a brand's latest real Delivered orders — game, package and when —
 * with no contact data, wallet orders, test orders or other brands' orders.
 */
class RecentPurchasesControllerTest extends TestCase
{
    use RefreshDatabase;

    private Game $game;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'is_active' => true]);
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR']);
        $this->package = Package::query()->create([
            'game_id' => $this->game->id,
            'supplier_id' => $supplier->id,
            'supplier_package_ref' => 'ML86',
            'name' => '86 Diamonds',
            'cost_price' => 500,
            'standard_selling_price' => 600,
            'is_active' => true,
        ]);
    }

    private function order(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-'.uniqid(),
            'customer_name' => 'Ahmad Razak',
            'customer_email' => 'buyer@example.com',
            'customer_phone' => '+60111234567',
            'player_id' => '123456',
            'game_id' => $this->game->id,
            'package_id' => $this->package->id,
            'cost_price' => 500,
            'standard_selling_price' => 600,
            'selling_price' => 600,
            'transaction_fee' => 0,
            'final_amount' => 600,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::Delivered->value,
            'delivered_at' => now()->subMinutes(5),
        ], $overrides));
    }

    public function test_it_lists_delivered_orders_newest_first_with_only_game_package_and_time(): void
    {
        $this->order(['delivered_at' => now()->subHours(7)]);
        $this->order(['delivered_at' => now()->subMinutes(3)]);

        $response = $this->getJson('/api/catalog/recent-purchases')->assertOk();

        $items = $response->json();
        $this->assertCount(2, $items);
        $this->assertSame(['game_name', 'package_name', 'delivered_at'], array_keys($items[0]));
        $this->assertSame('Mobile Legends', $items[0]['game_name']);
        $this->assertSame('86 Diamonds', $items[0]['package_name']);
        // Newest first; an old order still shows (no age cut-off, founder 2026-11-27).
        $this->assertTrue(strtotime($items[0]['delivered_at']) > strtotime($items[1]['delivered_at']));
        $response->assertDontSee('buyer@example.com')->assertDontSee('Ahmad')->assertDontSee('123456')->assertDontSee('PG-');
    }

    public function test_it_leaves_out_undelivered_test_and_wallet_orders(): void
    {
        $this->order(['delivery_status' => DeliveryStatus::Failed->value]);
        $this->order(['delivery_status' => DeliveryStatus::Pending->value, 'delivered_at' => null]);
        $this->order(['delivery_status' => DeliveryStatus::PartiallyDelivered->value]);
        $this->order(['is_test' => true]);
        $reseller = Reseller::query()->create(['business_name' => 'Acme Reseller', 'is_active' => true]);
        // A wallet order carries the primary's affiliate_id (ADR-073 decision 5).
        $this->order(['wallet_reseller_id' => $reseller->id]);

        $this->getJson('/api/catalog/recent-purchases')->assertOk()->assertExactJson([]);
    }

    public function test_it_is_scoped_to_the_storefront_brand(): void
    {
        $brandB = Affiliate::query()->create(['business_name' => 'Soloz Store', 'markup_pct' => 5, 'status' => 'active']);
        AffiliateDomain::query()->create([
            'affiliate_id' => $brandB->id,
            'hostname' => 'solozstore.my',
            'status' => AffiliateDomainStatus::Active,
            'is_primary' => true,
        ]);
        $this->order();
        $this->order(['affiliate_id' => $brandB->id]);

        $this->assertCount(1, $this->getJson('/api/catalog/recent-purchases')->json());
        $this->assertCount(1, $this->getJson('/api/catalog/recent-purchases', ['X-Storefront-Host' => 'solozstore.my'])->json());
    }

    public function test_it_returns_at_most_ten(): void
    {
        foreach (range(1, 12) as $i) {
            $this->order(['delivered_at' => now()->subMinutes($i)]);
        }

        $this->assertCount(10, $this->getJson('/api/catalog/recent-purchases')->json());
    }

    public function test_the_platform_switch_turns_it_off_at_once_even_when_cached(): void
    {
        $this->order();
        $this->assertCount(1, $this->getJson('/api/catalog/recent-purchases')->json());

        PlatformSettings::current()->update(['recent_purchases_ticker_enabled' => false]);

        $this->getJson('/api/catalog/recent-purchases')->assertOk()->assertExactJson([]);
    }

    public function test_the_switch_is_on_by_default_and_saved_from_settings(): void
    {
        Cache::flush();
        $this->assertTrue(PlatformSettings::current()->recent_purchases_ticker_enabled);

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->putJson('/api/settings/platform', [
            'maintenance_mode' => false,
            'vip_spend_threshold_sen' => 500000,
            'recent_purchases_ticker_enabled' => false,
        ])->assertOk()->assertJsonPath('recent_purchases_ticker_enabled', false);

        $this->assertFalse(PlatformSettings::current()->fresh()->recent_purchases_ticker_enabled);
    }
}
