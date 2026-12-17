<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\GameContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-029 decision 11: per-game SEO list+edit screen — data stays on Game. */
class GameSeoControllerTest extends TestCase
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

    /** @param array<string, mixed> $fields */
    private function content(Game $game, array $fields, string $locale = 'ms'): void
    {
        GameContent::query()->create(array_merge(['game_id' => $game->id, 'locale' => $locale], $fields));
    }

    // ADR-140 decision 8: the list's status is the content status, not "title and
    // description filled" (which read "missing" for every game after ADR-120).
    public function test_index_marks_the_content_status_of_each_game(): void
    {
        $this->actingAsSuperAdmin();
        $this->game('empty-game');
        $this->content($this->game('draft-game'), ['summary' => 'Ringkasan']);
        $this->content($this->game('published-game'), ['summary' => 'Ringkasan', 'published_at' => '2026-11-12 03:00:00']);

        $response = $this->getJson('/api/seo/games');

        $response->assertOk();
        $byStatus = collect($response->json())->pluck('content_status', 'slug');
        $this->assertSame(['ms' => 'empty', 'en' => 'empty'], $byStatus['empty-game']);
        $this->assertSame(['ms' => 'draft', 'en' => 'empty'], $byStatus['draft-game']);
        $this->assertSame(['ms' => 'published', 'en' => 'empty'], $byStatus['published-game']);
        $this->assertArrayNotHasKey('seo_status', $response->json('0'));
        $this->assertArrayNotHasKey('contents', $response->json('0'), 'the list never carries the bodies');
        $this->assertArrayNotHasKey('content_about', $response->json('0'));
    }

    public function test_index_filters_by_content_status(): void
    {
        $this->actingAsSuperAdmin();
        $this->game('empty-game');
        $this->content($this->game('draft-game'), ['summary' => 'Ringkasan']);

        $response = $this->getJson('/api/seo/games?filter=ms:empty');

        $response->assertOk();
        $this->assertCount(1, $response->json());
        $this->assertSame('empty-game', $response->json('0.slug'));
    }

    public function test_show_carries_the_content_and_its_status(): void
    {
        $this->actingAsSuperAdmin();
        $game = $this->game('valorant');
        $this->content($game, ['summary' => 'Ringkasan', 'faq' => [['question' => 'Q?', 'answer' => 'A.']]]);

        $this->getJson("/api/seo/games/{$game->id}")
            ->assertOk()
            ->assertJsonPath('contents.0.locale', 'ms')
            ->assertJsonPath('contents.0.regions', ['Malaysia'])
            ->assertJsonPath('contents.0.status', 'draft')
            ->assertJsonPath('contents.0.summary', 'Ringkasan')
            ->assertJsonPath('contents.0.faq.0.question', 'Q?')
            ->assertJsonPath('contents.1.locale', 'en')
            ->assertJsonPath('contents.1.status', 'empty')
            ->assertJsonMissingPath('content_summary');
    }

    public function test_index_search_matches_by_name(): void
    {
        $this->actingAsSuperAdmin();
        $this->game('mobile-legends', ['name' => 'Mobile Legends']);
        $this->game('free-fire', ['name' => 'Free Fire']);

        $response = $this->getJson('/api/seo/games?search=Mobile');

        $response->assertOk();
        $this->assertCount(1, $response->json());
        $this->assertSame('Mobile Legends', $response->json('0.name'));
    }

    public function test_show_returns_the_full_game_row(): void
    {
        $this->actingAsSuperAdmin();
        $game = $this->game('mobile-legends', ['seo_title' => 'ML Top Up']);

        $response = $this->getJson("/api/seo/games/{$game->id}");

        $response->assertOk();
        $this->assertSame('ML Top Up', $response->json('seo_title'));
    }

    public function test_update_persists_seo_fields(): void
    {
        $this->actingAsSuperAdmin();
        $game = $this->game('mobile-legends');

        $response = $this->putJson("/api/seo/games/{$game->id}", [
            'seo_title' => 'Top Up ML Murah',
            'seo_description' => 'Best MLBB diamond top up.',
            'no_index' => true,
        ]);

        $response->assertOk();
        $this->assertSame('Top Up ML Murah', $response->json('seo_title'));
        $this->assertTrue($response->json('no_index'));
        $this->assertDatabaseHas('games', ['id' => $game->id, 'seo_title' => 'Top Up ML Murah', 'no_index' => 1]);
    }

    public function test_update_rejects_a_seo_title_over_seventy_characters(): void
    {
        $this->actingAsSuperAdmin();
        $game = $this->game('mobile-legends');

        $this->putJson("/api/seo/games/{$game->id}", ['seo_title' => str_repeat('a', 71)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('seo_title');
    }

    public function test_update_rejects_a_seo_description_over_one_hundred_sixty_characters(): void
    {
        $this->actingAsSuperAdmin();
        $game = $this->game('mobile-legends');

        $this->putJson("/api/seo/games/{$game->id}", ['seo_description' => str_repeat('a', 161)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('seo_description');
    }
}
