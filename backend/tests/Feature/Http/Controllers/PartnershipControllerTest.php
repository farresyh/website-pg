<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\Game;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\ResellerTier;
use App\Models\Supplier;
use App\Services\Affiliate\AffiliateDomainStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-133 2026-12-28 addendum: the public partnership page's facts are sign-up's own. */
class PartnershipControllerTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/catalog/partnership';

    protected function setUp(): void
    {
        parent::setUp();
        $this->primaryAffiliate();
        config(['services.onboarding.url' => 'https://onboarding.example.test/', 'services.reseller_portal.url' => 'https://portal.example.test/']);
        PlatformSettings::current()->update(['partner_applications_open' => true]);

        $this->tier(['name' => 'Tier SS', 'markup_percent' => 3, 'sort_order' => 1, 'self_serve_first_topup_sen' => 30000]);
        $this->tier(['name' => 'Tier S', 'markup_percent' => 4, 'sort_order' => 2, 'self_serve_first_topup_sen' => 10000]);
        // On the price list, but not offered at sign-up; and an offered one switched off.
        $this->tier(['name' => 'Tier A', 'markup_percent' => 5, 'show_on_price_list' => true]);
        $this->tier(['name' => 'Tier Old', 'markup_percent' => 6, 'is_active' => false, 'self_serve_first_topup_sen' => 5000]);

        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'reseller_code' => 'MLMY', 'is_active' => true]);
        Package::query()->create([
            'game_id' => $game->id, 'name' => '86 Diamonds', 'denomination' => 86, 'cost_price' => 1000, 'standard_selling_price' => 1200,
            'supplier_id' => Supplier::query()->create(['name' => 'S', 'slug' => 's', 'api_config' => [], 'currency' => 'MYR'])->id,
            'supplier_package_ref' => 'A', 'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function tier(array $overrides): ResellerTier
    {
        return ResellerTier::query()->create(['is_active' => true, 'show_on_price_list' => false, 'sort_order' => 0, ...$overrides]);
    }

    public function test_it_lists_only_the_tiers_sign_up_offers_and_never_a_markup_or_cost(): void
    {
        $body = $this->getJson(self::PATH)->assertOk()->json();

        $this->assertSame(['tiers', 'samples', 'documents', 'apply_url', 'login_url'], array_keys($body));
        $this->assertSame([['Tier S', 10000], ['Tier SS', 30000]], array_map(fn (array $t) => [$t['name'], $t['first_topup_sen']], $body['tiers']));
        $this->assertSame(['id', 'name', 'first_topup_sen'], array_keys($body['tiers'][0]));
        $this->assertSame([1040, 1030], array_column($body['samples']['packages'][0]['prices'], 'price_sen'));
        $this->assertSame(['individual' => ['ic_front', 'ic_back', 'bank_statement'], 'company' => ['ssm', 'bank_statement']], $body['documents']);
        $this->assertStringNotContainsString('markup', json_encode($body));
        $this->assertStringNotContainsString('cost', json_encode($body));
    }

    public function test_the_links_follow_the_sign_up_switch(): void
    {
        $open = $this->getJson(self::PATH)->json();
        $this->assertSame('https://onboarding.example.test/apply', $open['apply_url']);
        $this->assertSame('https://portal.example.test/login', $open['login_url']);

        PlatformSettings::current()->update(['partner_applications_open' => false]);

        $closed = $this->getJson(self::PATH)->json();
        $this->assertNull($closed['apply_url']);
        $this->assertCount(2, $closed['tiers'], 'closing sign-ups keeps the page');
    }

    public function test_the_page_is_off_with_no_tier_to_offer(): void
    {
        ResellerTier::query()->update(['self_serve_first_topup_sen' => null]);

        $this->assertSame(['tiers' => []], $this->getJson(self::PATH)->assertOk()->json());
    }

    public function test_the_page_is_off_on_another_owned_brand(): void
    {
        $brand = Affiliate::query()->create(['business_name' => 'House Brand', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true]);
        AffiliateDomain::query()->create(['affiliate_id' => $brand->id, 'hostname' => 'housebrand.my', 'status' => AffiliateDomainStatus::Active, 'is_primary' => true]);

        $this->assertSame(['tiers' => []], $this->getJson(self::PATH, ['X-Storefront-Host' => 'housebrand.my'])->assertOk()->json());
    }
}
