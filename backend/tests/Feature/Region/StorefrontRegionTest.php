<?php

namespace Tests\Feature\Region;

use App\Models\Affiliate;
use App\Models\Game;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Services\NightMarket\NightMarketCardUnavailableException;
use App\Services\NightMarket\NightMarketCheckout;
use App\Services\Region\Region;
use App\Services\Region\RegionDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\OffersMembershipPayment;
use Tests\Support\ForeignCheckout;
use Tests\TestCase;

/**
 * ADR-154 2026-12-16 PR 7 addendum, points 1–8: one region per storefront
 * request, beside the brand; a closed region answers rather than crashes;
 * what Malaysia alone sells stays hidden abroad, at the endpoints as well as
 * in the menu.
 */
class StorefrontRegionTest extends TestCase
{
    use ForeignCheckout;
    use OffersMembershipPayment;
    use RefreshDatabase;

    private const SG = ['X-Storefront-Region' => 'SG'];

    private function sellInSingapore(): void
    {
        $this->primaryAffiliate()->update(['regions' => ['SG']]);
    }

    private function game(array $attributes = []): Game
    {
        $supplier = Supplier::query()->firstOrCreate(['slug' => 'gamevion'], ['name' => 'Gamevion', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(array_merge(['name' => 'Free Fire', 'slug' => 'free-fire', 'is_active' => true], $attributes));
        Package::query()->create([
            'game_id' => $game->id, 'name' => '100 Diamonds', 'cost_price' => 900, 'standard_selling_price' => 1000,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'A'.$game->id, 'is_active' => true,
        ]);

        return $game;
    }

    public function test_no_header_is_malaysia(): void
    {
        $this->primaryAffiliate();
        $this->game();

        $branding = $this->getJson('/api/catalog/branding')->assertOk();
        $this->assertSame(['code' => 'MY', 'currency' => 'MYR', 'open' => true], array_diff_key($branding->json('region'), ['display' => 0]));
        // PR 7b addendum, points 15–16: Malaysia's own MYR amounts, unchanged.
        $this->assertSame(['RM100.00', 'RM300.00', 'RM600.00'], array_column($branding->json('region.display.spend_picks_money'), 'display'));
        $this->assertSame(10000, $branding->json('region.display.savings_badge_from_money.minor'));
        $this->assertSame('MYR', $this->getJson('/api/catalog/games')->json('0.price_from_money.currency'));
    }

    public function test_a_region_the_brand_does_not_sell_in_is_a_coded_404(): void
    {
        $this->primaryAffiliate();

        $this->getJson('/api/catalog/games', self::SG)->assertNotFound()->assertJsonPath('code', 'unknown_storefront_region');
        $this->getJson('/api/catalog/games', ['X-Storefront-Region' => 'XX'])->assertNotFound()->assertJsonPath('code', 'unknown_storefront_region');
    }

    public function test_only_an_owned_brand_sells_abroad(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Acme', 'markup_pct' => 0, 'is_owned' => false, 'regions' => ['SG']]);

        $this->assertTrue($affiliate->sellsIn(Region::MY));
        $this->assertFalse($affiliate->sellsIn(Region::SG));
        $this->assertTrue($affiliate->forceFill(['is_owned' => true])->sellsIn(Region::SG));
        $this->assertFalse($affiliate->sellsIn(Region::PH));
    }

    public function test_a_closed_region_shows_no_price_and_its_checkout_answers_503(): void
    {
        $this->sellInSingapore();
        $game = $this->game();

        $this->getJson('/api/catalog/branding', self::SG)->assertOk()
            ->assertJsonPath('region', ['code' => 'SG', 'currency' => 'SGD', 'open' => false, 'display' => null])
            ->assertJsonPath('regions', ['MY', 'SG']);
        $listed = $this->getJson('/api/catalog/games', self::SG)->assertOk()->json('0');
        $this->assertArrayNotHasKey('price_from_sen', $listed);
        $this->assertNull($listed['price_from_money']);
        $this->assertNull($this->getJson("/api/catalog/games/{$game->slug}/packages", self::SG)->json('0.selling_price_money'));

        $this->postJson('/api/checkout/preview-totals', [
            'game_id' => $game->id, 'package_id' => $game->packages()->value('id'), 'player_id' => '123456', 'customer_email' => 'buyer@example.com',
        ], self::SG)->assertStatus(503)->assertJsonPath('code', 'region_closed');
    }

    public function test_an_open_region_prices_the_catalog_in_its_currency(): void
    {
        $this->sellInSingapore();
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->game();

        $money = $this->getJson('/api/catalog/games', self::SG)->assertOk()->json('0.price_from_money');

        $this->assertSame('SGD', $money['currency']);
        $this->assertTrue($this->getJson('/api/catalog/branding', self::SG)->json('region.open'));
    }

    /** PR 7b addendum, points 15–16: the copy's MYR amounts converted, the picks rounded to read at a glance. */
    public function test_an_open_region_converts_the_copys_amounts_from_myr(): void
    {
        $this->sellInSingapore();
        $this->quote('SGD', self::SGD_PER_MYR);

        $display = $this->getJson('/api/catalog/branding', self::SG)->json('region.display');

        $this->assertSame('SGD', $display['savings_badge_from_money']['currency']);
        $this->assertSame(['S$30.00', 'S$95.00', 'S$200.00'], array_column($display['spend_picks_money'], 'display'));
        $this->assertSame('S$95.00', $display['spend_default_money']['display']);
        $this->assertSame([150000, 450000, 900000], array_map(fn (int $sen) => RegionDisplay::readable($sen, Region::PH), [153487, 460460, 920920]));
    }

    public function test_login_games_and_joki_are_malaysias(): void
    {
        $this->sellInSingapore();
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->game();
        $login = $this->game(['name' => 'Roblox', 'slug' => 'roblox', 'validation_rules' => ['credential_fields' => [['key' => 'username', 'label' => 'Username', 'identifier' => true]]]]);

        $this->assertContains('roblox', array_column($this->getJson('/api/catalog/games')->json(), 'slug'));
        $this->assertSame(['free-fire'], array_column($this->getJson('/api/catalog/games', self::SG)->json(), 'slug'));
        $this->getJson("/api/catalog/games/{$login->slug}", self::SG)->assertNotFound();

        // PR 7b addendum, point 9: a game page names the regions that sell it, for hreflang.
        $this->assertSame(['MY', 'SG'], $this->getJson('/api/catalog/games/free-fire')->json('regions'));
        $this->assertSame(['MY'], $this->getJson('/api/catalog/games/roblox')->json('regions'));

        $this->getJson('/api/joki/catalog', self::SG)->assertForbidden();
    }

    public function test_the_brands_capabilities_follow_the_region(): void
    {
        $this->sellInSingapore();
        $this->primaryAffiliate()->update(['night_market_enabled' => true, 'membership_enabled' => true]);
        PlatformSettings::current()->update(['night_market_enabled' => true, 'membership_enabled' => true]);
        $this->offerMembershipPayment();

        $this->assertTrue($this->getJson('/api/catalog/branding')->json('capabilities.night_market'));
        $this->assertTrue($this->getJson('/api/catalog/branding')->json('capabilities.membership'));

        $abroad = $this->getJson('/api/catalog/branding', self::SG)->json('capabilities');
        $this->assertFalse($abroad['night_market']);
        $this->assertFalse($abroad['price_list']);
        $this->assertFalse($abroad['joki']);
        $this->assertFalse($abroad['membership'], 'no plan is priced in SGD');
        $this->assertSame(['tiers' => [], 'groups' => []], $this->getJson('/api/catalog/reseller-price-list', self::SG)->json());
    }

    public function test_a_night_market_card_is_refused_abroad_where_it_is_offered(): void
    {
        $this->primaryAffiliate()->update(['night_market_enabled' => true]);
        PlatformSettings::current()->update(['night_market_enabled' => true]);
        $game = $this->game();

        $this->expectException(NightMarketCardUnavailableException::class);
        $this->expectExceptionMessage('Night Market is available in Malaysia only.');

        app(NightMarketCheckout::class)->offer(1, null, $this->primaryAffiliate(), Region::SG, $game, $game->packages()->firstOrFail(), false, PlatformSettings::current());
    }

    public function test_a_region_path_is_its_prefix(): void
    {
        $this->assertSame(['', '/sg', '/ph'], array_map(fn (Region $r) => $r->path(), Region::cases()));
    }
}
