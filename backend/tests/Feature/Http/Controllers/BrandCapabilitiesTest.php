<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateDomain;
use App\Models\AffiliateGame;
use App\Models\Game;
use App\Models\JokiSetting;
use App\Models\MembershipPlan;
use App\Models\PlatformSettings;
use App\Models\PlayerValidatorProfile;
use App\Models\ResellerTier;
use App\Services\Joki\JokiCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\OffersMembershipPayment;
use Tests\TestCase;

/**
 * ADR-140 2026-11-22 addendum (2): `capabilities` on the branding payload is
 * the storefront's one answer to "does this brand offer X". It must never
 * disagree with the feature's own endpoint, or a page would promise a feature
 * whose page 404s (or hide one that works). Checked for each kind of brand.
 */
class BrandCapabilitiesTest extends TestCase
{
    use OffersMembershipPayment;
    use RefreshDatabase;

    private const OWNED = 'owned.test';

    private const AFFILIATE = 'affiliate.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerMembershipPayment();
        Cache::flush();

        PlatformSettings::current()->update(['membership_enabled' => true, 'night_market_enabled' => true]);
        JokiSetting::current()->update(['is_enabled' => true]);
        app(JokiCatalog::class)->ensure();
        MembershipPlan::query()->create(['name' => 'Tier 1', 'fee_sen' => 890, 'quota_sen' => 10000, 'discount_percent' => 5]);
        ResellerTier::query()->create(['name' => 'Gold', 'markup_percent' => 3, 'is_active' => true, 'show_on_price_list' => true, 'sort_order' => 1, 'self_serve_first_topup_sen' => 10000]);

        $primary = $this->primaryAffiliate();
        $primary->forceFill(['joki_enabled' => true, 'night_market_enabled' => true])->save();
        AffiliateBranding::query()->create(['affiliate_id' => $primary->id, 'store_name' => 'PekanGame']);

        // An owned brand with Membership and Joki switched off.
        $this->brand(self::OWNED, ['is_owned' => true, 'membership_enabled' => false, 'joki_enabled' => false]);
        // An affiliate whose switches are on: an affiliate never gets either.
        // It also hides the one checkable game, so it has no Game ID Checker.
        $affiliate = $this->brand(self::AFFILIATE, ['is_owned' => false, 'membership_enabled' => true, 'joki_enabled' => true, 'night_market_enabled' => true]);

        $game = $this->checkableGame();
        AffiliateGame::withoutAffiliateScope()->create(['affiliate_id' => $affiliate->id, 'game_id' => $game->id, 'is_visible' => false]);
    }

    public function test_each_kind_of_brand_gets_its_own_capabilities(): void
    {
        $this->assertSame(
            ['membership' => true, 'joki' => true, 'night_market' => true, 'price_list' => true, 'check_id' => true, 'partnership' => true, 'pekanclip' => false],
            $this->capabilities(),
        );
        $this->assertSame(
            ['membership' => false, 'joki' => false, 'night_market' => false, 'price_list' => false, 'check_id' => true, 'partnership' => false, 'pekanclip' => false],
            $this->capabilities(self::OWNED),
        );
        $this->assertSame(
            ['membership' => false, 'joki' => false, 'night_market' => false, 'price_list' => false, 'check_id' => false, 'partnership' => false, 'pekanclip' => false],
            $this->capabilities(self::AFFILIATE),
        );
    }

    /**
     * ADR-148 SEO/GEO addendum G8: after PekanClip's launch the primary brand links to it; no
     * other brand ever does (ADR-140: another brand never names the primary), and closing
     * sign-ups later keeps the link (G3: the launch is once).
     */
    public function test_pekanclip_is_offered_by_the_primary_brand_only_after_launch(): void
    {
        PlatformSettings::current()->update(['clipper_signups_open' => true]);
        PlatformSettings::current()->update(['clipper_signups_open' => false]);

        $this->assertTrue($this->capabilities()['pekanclip']);
        $this->assertFalse($this->capabilities(self::OWNED)['pekanclip']);
        $this->assertFalse($this->capabilities(self::AFFILIATE)['pekanclip']);
    }

    public function test_every_capability_matches_its_own_endpoint_on_every_brand(): void
    {
        foreach ([null, self::OWNED, self::AFFILIATE] as $host) {
            $headers = $host === null ? [] : ['X-Storefront-Host' => $host];
            $capabilities = $this->capabilities($host);

            // The storefront reads each endpoint this way (listPlans, getJokiCatalog,
            // getResellerPriceList, listPlayerCheckFamilies).
            $this->assertSame($capabilities['membership'], $this->getJson('/api/membership/plans', $headers)->assertOk()->json() !== [], "membership on {$host}");
            $this->assertSame($capabilities['joki'], $this->getJson('/api/joki/catalog', $headers)->isOk(), "joki on {$host}");
            $this->assertSame($capabilities['night_market'], $this->getJson('/api/night-market/cards', $headers)->status() !== 403, "night market on {$host}");
            $this->assertSame($capabilities['price_list'], $this->getJson('/api/catalog/reseller-price-list', $headers)->assertOk()->json('tiers') !== [], "price list on {$host}");
            $this->assertSame($capabilities['partnership'], $this->getJson('/api/catalog/partnership', $headers)->assertOk()->json('tiers') !== [], "partnership on {$host}");
            $this->assertSame($capabilities['check_id'], $this->getJson('/api/catalog/player-check/families', $headers)->assertOk()->json('families') !== [], "check id on {$host}");
        }
    }

    public function test_membership_and_joki_turn_off_with_the_global_switch_or_nothing_to_sell(): void
    {
        MembershipPlan::query()->delete();
        JokiSetting::current()->update(['is_enabled' => false]);

        $capabilities = $this->capabilities();

        $this->assertFalse($capabilities['membership']);
        $this->assertFalse($capabilities['joki']);
    }

    public function test_the_storefront_facts_come_from_platform_settings(): void
    {
        $this->assertSame(PlatformSettings::DEFAULT_DELIVERY_ESTIMATE, $this->getJson('/api/catalog/branding')->json('delivery_estimate'));
        $this->assertNull($this->getJson('/api/catalog/branding')->json('support_hours'));

        PlatformSettings::current()->update(['delivery_estimate' => 'Usually 1–5 minutes', 'support_hours' => '11am – 2am daily']);

        $response = $this->getJson('/api/catalog/branding', ['X-Storefront-Host' => self::AFFILIATE]);
        $this->assertSame('Usually 1–5 minutes', $response->json('delivery_estimate'));
        $this->assertSame('11am – 2am daily', $response->json('support_hours'));
    }

    /** @return array<string, bool> */
    private function capabilities(?string $host = null): array
    {
        $headers = $host === null ? [] : ['X-Storefront-Host' => $host];

        return $this->getJson('/api/catalog/branding', $headers)->assertOk()->json('capabilities');
    }

    private function brand(string $host, array $attributes): Affiliate
    {
        $brand = Affiliate::query()->create(array_merge([
            'business_name' => $host,
            'email' => "owner@{$host}",
            'markup_pct' => 0,
            'max_markup_pct' => 30,
            'status' => 'active',
        ], $attributes));
        $brand->forceFill($attributes)->save();
        AffiliateDomain::query()->create(['affiliate_id' => $brand->id, 'hostname' => $host, 'status' => 'active']);

        return $brand;
    }

    private function checkableGame(): Game
    {
        $profile = PlayerValidatorProfile::query()->create([
            'name' => 'Mobile Legends Validator', 'key' => 'mlbb',
            'public_name' => 'Mobile Legends', 'public_slug' => 'mobile-legends',
        ]);
        $game = Game::query()->create([
            'name' => 'Mobile Legends Malaysia', 'slug' => 'mobile-legends-malaysia', 'is_active' => true,
            'player_validator_enabled' => true, 'player_validator_profile_id' => $profile->id,
            'validation_rules' => ['extra_field' => 'server_id'],
        ]);
        $profile->mappings()->create(['country_code' => 'MY', 'country_name' => 'Malaysia', 'game_id' => $game->id]);

        return $game;
    }
}
