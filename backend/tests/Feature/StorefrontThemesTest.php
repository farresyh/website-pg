<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Support\StorefrontThemes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-150: the generated theme list, the old-pair mapping and its backfill. */
class StorefrontThemesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_offers_affiliates_every_theme_but_digital_architect(): void
    {
        $this->assertTrue(StorefrontThemes::exists('default'));
        $this->assertNotContains('default', StorefrontThemes::affiliateSelectable());
        $this->assertContains('black-gold', StorefrontThemes::affiliateSelectable());
        $this->assertNotContains('bumblebee-dark', StorefrontThemes::affiliateSelectable());
        $this->assertSame(['bumblebee', 'redgiants', 'emerald', 'cobalt'], StorefrontThemes::legacyAffiliatePresets());
    }

    public function test_the_old_pair_and_the_theme_map_both_ways(): void
    {
        $this->assertSame('black-gold', StorefrontThemes::fromLegacy('bumblebee', 'dark'));
        $this->assertSame('emerald', StorefrontThemes::fromLegacy('emerald', 'light'));
        $this->assertSame('default', StorefrontThemes::fromLegacy(null, null));
        $this->assertSame('default', StorefrontThemes::fromLegacy('ocean', 'light'));
        // Every dark theme reads as Cyber Bumblebee dark to a storefront that predates `theme`.
        $this->assertSame(['bumblebee', 'dark'], StorefrontThemes::toLegacy('black-gold'));
        $this->assertSame(['bumblebee', 'dark'], StorefrontThemes::toLegacy('crimson-night'));
        $this->assertSame(['cobalt', 'light'], StorefrontThemes::toLegacy('cobalt'));
    }

    public function test_the_backfill_then_the_move_give_each_old_pair_its_theme(): void
    {
        $expected = [['bumblebee', 'dark', 'black-gold'], ['bumblebee', 'light', 'bumblebee'], ['emerald', 'dark', 'emerald'], ['default', 'light', 'default'], ['cobalt', 'light', 'cobalt']];
        foreach ($expected as [$preset, $mode]) {
            $affiliate = Affiliate::query()->create(['business_name' => "{$preset} {$mode}", 'email' => "{$preset}-{$mode}@x.test", 'markup_pct' => 0, 'status' => 'active']);
            AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $affiliate->id, 'store_name' => 'S', 'theme_preset' => $preset, 'theme_mode' => $mode]);
        }

        $backfill = require database_path('migrations/2026_11_30_100000_add_theme_to_affiliate_branding_table.php');
        $move = require database_path('migrations/2026_11_30_110000_move_bumblebee_dark_to_black_gold.php');
        $backfill->down();
        $backfill->up();
        $move->up();

        foreach ($expected as [$preset, $mode, $theme]) {
            $this->assertSame($theme, AffiliateBranding::withoutAffiliateScope()->where('theme_preset', $preset)->where('theme_mode', $mode)->value('theme'), "{$preset} + {$mode}");
            $this->assertTrue(StorefrontThemes::exists($theme), $theme);
        }
    }
}
