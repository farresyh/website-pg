<?php

namespace Tests\Feature\Region;

use App\Models\AdminUser;
use App\Models\AffiliateSeoSettings;
use App\Models\SeoRegionText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-154 2026-12-16 PR 7b-3 addendum: SEO text per region, platform-wide.
 * Abroad a blank field stays blank, never Malaysia's text.
 */
class SeoRegionTextTest extends TestCase
{
    use RefreshDatabase;

    private const SG = ['X-Storefront-Region' => 'SG'];

    private const MALAY = [
        'default_meta_title' => '{store_name} - Top Up Game Murah di Malaysia',
        'default_meta_description' => 'Top up di {store_name}. Bayar terus tanpa akaun.',
        'meta_title_template' => 'Top Up {game_name} Murah | {store_name}',
        'meta_description_template' => 'Top up {game_name} di {store_name}.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $primary = $this->primaryAffiliate();
        $primary->update(['regions' => ['SG']]);
        AffiliateSeoSettings::query()->create(['affiliate_id' => $primary->id, ...self::MALAY, 'ga_measurement_id' => 'G-ABC123']);
    }

    public function test_malaysia_reads_the_primarys_text_as_before(): void
    {
        $this->getJson('/api/catalog/seo/settings')->assertOk()->assertJson(self::MALAY);
    }

    public function test_a_blank_region_sends_no_text_never_malaysias(): void
    {
        $this->getJson('/api/catalog/seo/settings', self::SG)
            ->assertOk()
            ->assertJson(array_fill_keys(SeoRegionText::FIELDS, null) + ['ga_measurement_id' => 'G-ABC123']);
    }

    public function test_a_region_reads_its_own_text(): void
    {
        SeoRegionText::query()->create(['region' => 'SG', 'meta_title_template' => 'Top Up {game_name} in {country} | {store_name}']);

        $this->getJson('/api/catalog/seo/settings', self::SG)
            ->assertJsonPath('meta_title_template', 'Top Up {game_name} in {country} | {store_name}')
            ->assertJsonPath('default_meta_title', null);
        $this->getJson('/api/catalog/seo/settings')->assertJsonPath('meta_title_template', self::MALAY['meta_title_template']);
    }

    public function test_the_admin_lists_every_foreign_region_and_saves_one(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        // A cached Singapore payload from before the save.
        $this->getJson('/api/catalog/seo/settings', self::SG)->assertJsonPath('default_meta_title', null);

        $this->getJson('/api/seo/regions')
            ->assertOk()
            ->assertJsonPath('0.region', 'SG')
            ->assertJsonPath('1.region', 'PH')
            ->assertJsonPath('1.country', 'the Philippines');

        $this->putJson('/api/seo/regions/SG', [
            'default_meta_title' => '{store_name} - Game Top Up in {country}',
            'default_meta_description' => '   ',
            'meta_title_template' => null,
            'meta_description_template' => null,
        ])->assertOk()->assertJsonPath('default_meta_title', '{store_name} - Game Top Up in {country}')->assertJsonPath('default_meta_description', null);

        $this->getJson('/api/catalog/seo/settings', self::SG)->assertJsonPath('default_meta_title', '{store_name} - Game Top Up in {country}');
    }

    public function test_the_admin_cannot_write_malaysia_or_an_unknown_region_here_and_keeps_the_limits(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson('/api/seo/regions/MY', [])->assertNotFound();
        $this->putJson('/api/seo/regions/ID', [])->assertNotFound();
        $this->putJson('/api/seo/regions/SG', ['default_meta_title' => str_repeat('a', 71)])->assertUnprocessable();
        $this->assertSame(0, SeoRegionText::query()->count());
    }

    public function test_a_region_save_clears_every_brands_cached_payload(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $primaryId = $this->primaryAffiliate()->id;
        Cache::put("catalog.public.seo.{$primaryId}.SG", ['stale' => true], 60);
        Cache::put("catalog.public.seo.{$primaryId}.PH", ['stale' => true], 60);

        $this->putJson('/api/seo/regions/SG', ['default_meta_title' => 'x'])->assertOk();

        $this->assertFalse(Cache::has("catalog.public.seo.{$primaryId}.SG"));
        $this->assertFalse(Cache::has("catalog.public.seo.{$primaryId}.PH"));
    }
}
