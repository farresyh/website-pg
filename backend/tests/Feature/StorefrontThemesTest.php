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
        $this->assertContains('bumblebee-dark', StorefrontThemes::affiliateSelectable());
        $this->assertSame(['bumblebee', 'redgiants', 'emerald', 'cobalt'], StorefrontThemes::legacyAffiliatePresets());
    }

    public function test_the_old_pair_and_the_theme_map_both_ways(): void
    {
        $this->assertSame('bumblebee-dark', StorefrontThemes::fromLegacy('bumblebee', 'dark'));
        $this->assertSame('emerald', StorefrontThemes::fromLegacy('emerald', 'dark'));
        $this->assertSame('default', StorefrontThemes::fromLegacy(null, null));
        $this->assertSame('default', StorefrontThemes::fromLegacy('ocean', 'light'));
        $this->assertSame(['bumblebee', 'dark'], StorefrontThemes::toLegacy('bumblebee-dark'));
        $this->assertSame(['cobalt', 'light'], StorefrontThemes::toLegacy('cobalt'));
    }

    public function test_the_backfill_gives_each_old_pair_its_theme(): void
    {
        $pairs = [['bumblebee', 'dark'], ['bumblebee', 'light'], ['emerald', 'dark'], ['default', 'light'], ['cobalt', 'light']];
        foreach ($pairs as [$preset, $mode]) {
            $affiliate = Affiliate::query()->create(['business_name' => "{$preset} {$mode}", 'email' => "{$preset}-{$mode}@x.test", 'markup_pct' => 0, 'status' => 'active']);
            AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $affiliate->id, 'store_name' => 'S', 'theme_preset' => $preset, 'theme_mode' => $mode]);
        }

        $migration = require database_path('migrations/2026_11_30_100000_add_theme_to_affiliate_branding_table.php');
        $migration->down();
        $migration->up();

        foreach ($pairs as [$preset, $mode]) {
            $this->assertSame(
                StorefrontThemes::fromLegacy($preset, $mode),
                AffiliateBranding::withoutAffiliateScope()->where('theme_preset', $preset)->where('theme_mode', $mode)->value('theme'),
                "{$preset} + {$mode}",
            );
        }
    }
}
