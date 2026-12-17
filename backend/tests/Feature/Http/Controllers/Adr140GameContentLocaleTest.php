<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AdminUser;
use App\Models\AffiliateBranding;
use App\Models\Game;
use App\Models\GameContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-140 2026-12-17 addendum (ADR-154 PR A): a game's content per locale.
 * Malaysia reads `ms`, Singapore and the Philippines read `en`; a blank or
 * draft English set shows nothing abroad and never falls back to Malay.
 */
class Adr140GameContentLocaleTest extends TestCase
{
    use RefreshDatabase;

    private const FAQ = [['question' => 'Q?', 'answer' => 'A.']];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['services.storefront.url' => 'https://pekangame.com']);
        AffiliateBranding::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        $this->primaryAffiliate()->update(['regions' => ['SG', 'PH']]);
    }

    private function game(string $slug = 'valorant'): Game
    {
        return Game::query()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_active' => true]);
    }

    private function content(Game $game, string $locale, string $summary, ?string $publishedAt = '2026-11-12 03:00:00'): void
    {
        GameContent::query()->create([
            'game_id' => $game->id, 'locale' => $locale, 'summary' => $summary,
            'about' => "{$summary} about", 'faq' => self::FAQ, 'published_at' => $publishedAt,
        ]);
    }

    /** @return array<string, string> */
    private function region(string $region): array
    {
        return $region === 'MY' ? [] : ['X-Storefront-Region' => $region];
    }

    private function summaryIn(string $region, string $slug = 'valorant'): ?string
    {
        $detail = $this->getJson("/api/catalog/games/{$slug}", $this->region($region))->assertOk()->json('content.summary');
        $row = collect($this->getJson('/api/catalog/games', $this->region($region))->assertOk()->json())->firstWhere('slug', $slug);
        $this->assertSame($detail, $row['content_summary'] ?? null, 'the index and the detail agree');

        return $detail;
    }

    public function test_each_region_reads_its_locale_and_the_payload_names_it(): void
    {
        $game = $this->game();
        $this->content($game, 'ms', 'Ringkasan');
        $this->content($game, 'en', 'Summary');

        $this->assertSame('Ringkasan', $this->summaryIn('MY'));
        $this->assertSame('Summary', $this->summaryIn('SG'));
        $this->assertSame('Summary', $this->summaryIn('PH'));
        $this->getJson('/api/catalog/games/valorant')->assertJsonPath('content.locale', 'ms');
        $this->getJson('/api/catalog/games/valorant', $this->region('SG'))->assertJsonPath('content.locale', 'en');
    }

    public function test_abroad_a_blank_or_draft_english_set_shows_nothing_and_never_malay(): void
    {
        $blank = $this->game('blank');
        $this->content($blank, 'ms', 'Ringkasan');
        $draft = $this->game('draft');
        $this->content($draft, 'ms', 'Ringkasan');
        $this->content($draft, 'en', 'Summary', null);

        foreach (['blank', 'draft'] as $slug) {
            $this->assertNull($this->summaryIn('SG', $slug));
            $this->getJson("/api/catalog/games/{$slug}", $this->region('SG'))->assertJsonMissingPath('content');
            $this->assertSame('Ringkasan', $this->summaryIn('MY', $slug));
        }
    }

    public function test_saving_one_locale_never_moves_the_other_locales_date(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $game = $this->game();
        $this->content($game, 'ms', 'Ringkasan');

        Carbon::setTestNow('2026-12-18 03:00:00');
        $this->putJson("/api/seo/games/{$game->id}/content/en", ['summary' => 'Summary', 'published' => true])
            ->assertOk()
            ->assertJsonPath('contents.0.locale', 'ms')
            ->assertJsonPath('contents.0.status', 'published')
            ->assertJsonPath('contents.1.locale', 'en')
            ->assertJsonPath('contents.1.regions', ['Singapore', 'the Philippines'])
            ->assertJsonPath('contents.1.status', 'published');
        Carbon::setTestNow();

        $game->refresh();
        $this->assertSame('2026-11-12 03:00:00', $game->contentIn('ms')->published_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-18 03:00:00', $game->contentIn('en')->published_at->format('Y-m-d H:i:s'));
    }

    public function test_a_locale_no_region_shows_is_not_found(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson("/api/seo/games/{$this->game()->id}/content/id", ['published' => false])->assertNotFound();
    }

    public function test_an_english_save_purges_the_cached_index_abroad(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $game = $this->game();
        $this->assertNull($this->summaryIn('SG'));

        $this->putJson("/api/seo/games/{$game->id}/content/en", ['summary' => 'Summary', 'published' => true])->assertOk();

        $this->assertSame('Summary', $this->summaryIn('SG'));
    }

    public function test_the_index_loads_every_games_content_in_one_query(): void
    {
        foreach (['a', 'b', 'c'] as $slug) {
            $this->content($this->game($slug), 'ms', "Ringkasan {$slug}");
        }

        DB::enableQueryLog();
        $this->getJson('/api/catalog/games')->assertOk();
        $contentQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'game_contents'));

        $this->assertCount(1, $contentQueries);
    }

    public function test_the_admin_list_filters_by_locale_and_status(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $both = $this->game('both');
        $this->content($both, 'ms', 'Ringkasan');
        $this->content($both, 'en', 'Summary');
        $this->content($this->game('malay-only'), 'ms', 'Ringkasan');

        $this->getJson('/api/seo/games')->assertOk()
            ->assertJsonPath('1.slug', 'malay-only')
            ->assertJsonPath('1.content_status', ['ms' => 'published', 'en' => 'empty']);
        $this->assertSame(['malay-only'], collect($this->getJson('/api/seo/games?filter=en:empty')->json())->pluck('slug')->all());
        $this->assertSame(['both', 'malay-only'], collect($this->getJson('/api/seo/games?filter=ms:published')->json())->pluck('slug')->all());
    }

    /**
     * The migration copies the Malay columns as they are: the FAQ's raw JSON
     * (no double encoding) and the publish date (no sitemap lastmod moves).
     */
    public function test_the_migration_copies_the_malay_columns_exactly(): void
    {
        $withContent = $this->game('with-content');
        $empty = $this->game('empty');
        DB::table('games')->where('id', $withContent->id)->update([
            'content_summary' => 'Ringkasan',
            'content_about' => 'Tentang',
            'content_faq' => json_encode(self::FAQ),
            'content_published_at' => '2026-11-12 03:00:00',
        ]);
        DB::table('games')->where('id', $empty->id)->update(['content_summary' => '']);

        Schema::drop('game_contents');
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_22_100000_create_game_contents_table.php');
        $migration->up();

        $this->assertSame(1, GameContent::query()->count());
        $copied = GameContent::query()->firstOrFail();
        $this->assertSame([$withContent->id, 'ms', 'Ringkasan', 'Tentang', self::FAQ], [$copied->game_id, $copied->locale, $copied->summary, $copied->about, $copied->faq]);
        $this->assertSame('2026-11-12 03:00:00', $copied->published_at->format('Y-m-d H:i:s'));
    }
}
