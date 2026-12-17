<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\Game;
use App\Models\GameContent;
use App\Models\Redirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-029 decisions 2/4/6/10: Overview + Global Settings/Meta Templates
 * tabs. Same admin.role:super_admin tier as Settings.
 */
class SeoControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsSuperAdmin(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
    }

    private function game(string $slug, array $overrides = []): Game
    {
        return Game::query()->create(array_merge([
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'is_active' => true,
        ], $overrides));
    }

    private function tracked(string $slug, string $status): Game
    {
        $game = $this->game($slug);
        if ($status !== 'empty') {
            GameContent::query()->create([
                'game_id' => $game->id, 'locale' => 'ms', 'summary' => 'Ringkasan',
                'published_at' => $status === 'published' ? '2026-11-12 03:00:00' : null,
            ]);
        }

        return $game;
    }

    // ADR-140 decision 8: one status (empty, draft, published) over the "tracked"
    // games: active and not noindex, the set the sitemap lists.
    public function test_overview_counts_the_content_status_of_tracked_games_only(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();
        $this->tracked('published-game', 'published');
        $this->tracked('draft-game', 'draft');
        $this->tracked('empty-game', 'empty');
        $this->game('inactive-game', ['is_active' => false]);
        $this->game('noindex-game', ['no_index' => true]);

        $response = $this->getJson('/api/seo/overview');

        $response->assertOk();
        $this->assertSame(3, $response->json('games.total'));
        $response->assertJsonPath('games.by_locale.0', ['locale' => 'ms', 'regions' => 'Malaysia', 'published' => 1, 'draft' => 1, 'empty' => 1]);
        $response->assertJsonPath('games.by_locale.1', ['locale' => 'en', 'regions' => 'Singapore, the Philippines', 'published' => 0, 'draft' => 0, 'empty' => 3]);
    }

    public function test_overview_asks_for_content_not_for_the_seo_overrides(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();
        $this->tracked('published-game', 'published');
        $this->tracked('empty-game', 'empty');

        $recommendations = $this->getJson('/api/seo/overview')->assertOk()->json('recommendations');

        $this->assertCount(2, $recommendations);
        $this->assertSame(['warning', '/admin/seo/games?filter=ms:empty'], [$recommendations[0]['severity'], $recommendations[0]['link']]);
        $this->assertStringContainsString('no page content for Malaysia', $recommendations[0]['message']);
        $this->assertSame(['info', '/admin/seo/games?filter=en:empty'], [$recommendations[1]['severity'], $recommendations[1]['link']]);
        $this->assertStringNotContainsString('SEO title', $recommendations[0]['message']);
    }

    public function test_overview_recommends_nothing_when_every_tracked_game_is_published(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();
        $game = $this->tracked('published-game', 'published');
        GameContent::query()->create(['game_id' => $game->id, 'locale' => 'en', 'summary' => 'Summary', 'published_at' => '2026-12-18 03:00:00']);

        $this->getJson('/api/seo/overview')->assertOk()->assertJsonPath('recommendations', []);
    }

    public function test_overview_sitemap_url_count_is_six_static_pages_plus_tracked_games(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();
        $this->game('game-one');
        $this->game('game-two');
        $this->game('noindex-game', ['no_index' => true]);

        $this->getJson('/api/seo/overview')->assertOk()->assertJsonPath('sitemap_url_count', 8);
    }

    public function test_settings_creates_a_default_row_on_first_access(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();

        $response = $this->getJson('/api/seo/settings');

        $response->assertOk();
        $this->assertDatabaseCount('affiliate_seo_settings', 1);
    }

    public function test_update_settings_persists_and_returns_the_new_values(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();

        $response = $this->putJson('/api/seo/settings', [
            'default_meta_title' => 'New Title',
            'ga_measurement_id' => 'G-XYZ999',
        ]);

        $response->assertOk();
        $this->assertSame('New Title', $response->json('default_meta_title'));
        $this->assertDatabaseHas('affiliate_seo_settings', ['default_meta_title' => 'New Title', 'ga_measurement_id' => 'G-XYZ999']);
    }

    /** ADR-151 decision 4: the admin uses the portal's charset rule, not just a length cap. */
    public function test_update_settings_rejects_a_pixel_id_that_could_break_out_of_a_script(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();

        foreach (['ga_measurement_id' => "G-1');alert(1)//", 'fb_pixel_id' => '1</script>', 'tiktok_pixel_id' => str_repeat('A', 65)] as $field => $value) {
            $this->putJson('/api/seo/settings', [$field => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->putJson('/api/seo/settings', ['ga_measurement_id' => 'G-90CM7L6VQB', 'fb_pixel_id' => '', 'tiktok_pixel_id' => 'C4ABCD.12_x-y'])
            ->assertOk()
            ->assertJsonPath('ga_measurement_id', 'G-90CM7L6VQB')
            ->assertJsonPath('fb_pixel_id', null);
    }

    public function test_update_settings_rejects_a_meta_title_over_seventy_characters(): void
    {
        $this->actingAsSuperAdmin();
        $this->primaryAffiliate();

        $this->putJson('/api/seo/settings', ['default_meta_title' => str_repeat('a', 71)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('default_meta_title');
    }

    public function test_update_settings_invalidates_both_the_public_seo_cache_and_the_robots_cache(): void
    {
        $this->actingAsSuperAdmin();
        $affiliate = $this->primaryAffiliate();
        Cache::put("catalog.public.seo.{$affiliate->id}.MY", ['stale' => true], 60);
        Cache::put('catalog.public.crawler_rules', ['stale' => true], 60);

        $this->putJson('/api/seo/settings', ['default_meta_title' => 'Fresh'])->assertOk();

        $this->assertFalse(Cache::has("catalog.public.seo.{$affiliate->id}.MY"));
        $this->assertFalse(Cache::has('catalog.public.crawler_rules'));
    }

    public function test_overview_redirect_total_counts_only_the_current_affiliates_rows(): void
    {
        $this->actingAsSuperAdmin();
        $affiliate = $this->primaryAffiliate();
        $other = Affiliate::query()->create(['business_name' => 'Other']);
        Redirect::query()->create(['affiliate_id' => $affiliate->id, 'from_path' => '/a', 'to_path' => '/b', 'status_code' => 301]);
        Redirect::query()->create(['affiliate_id' => $other->id, 'from_path' => '/c', 'to_path' => '/d', 'status_code' => 301]);

        $response = $this->getJson('/api/seo/overview');

        $response->assertOk();
        $this->assertSame(1, $response->json('redirects.total'));
    }
}
