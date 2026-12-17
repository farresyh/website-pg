<?php

namespace Tests\Feature\Services\Catalog;

use App\Models\Game;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Catalog\PackageAvailability;
use App\Services\Reseller\ResellerCatalogService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-147 decisions 3–7: a cutoff is a preference. Every channel's
 * cheapest-pick puts a sibling outside its cutoff first, and still sells the
 * one inside when nothing else can. `is_active` is never touched.
 * PG1 has a 23:45–0:15 WIB cutoff (00:45–01:15 MYT) in every test.
 */
class PackageAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Game $game;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->primaryAffiliate();
        $this->game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mlbb', 'reseller_code' => 'ML', 'is_active' => true]);
        $this->supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => []]);
    }

    private function package(string $ref, int $cost, ?array $cutoff = null, array $attributes = []): Package
    {
        SupplierProduct::query()->create([
            'supplier_id' => $this->supplier->id, 'external_ref' => $ref, 'name' => $ref, 'status_raw' => 'active',
            'price_sen' => $cost, 'last_synced_at' => now(), 'cutoff_start_min' => $cutoff[0] ?? null, 'cutoff_end_min' => $cutoff[1] ?? null,
        ]);

        return Package::query()->create([
            'game_id' => $this->game->id, 'name' => "86 Diamonds {$ref}", 'denomination' => 86,
            'cost_price' => $cost, 'standard_selling_price' => (int) round($cost * 1.15), 'markup_percent' => 15,
            'supplier_id' => $this->supplier->id, 'supplier_package_ref' => $ref, 'is_active' => true,
        ] + $attributes);
    }

    /** @return array{Package, Package} PG1 cheaper with a cutoff, PG2 dearer without */
    private function pair(): array
    {
        return [$this->package('ML86_PG1', 1000, [1425, 15]), $this->package('ML86_PG2', 1010)];
    }

    private function atWib(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-11-22 {$time}", 'Asia/Jakarta'));
    }

    public function test_outside_the_cutoff_the_cheapest_wins_as_before(): void
    {
        [$pg1] = $this->pair();
        $this->atWib('22:00');

        $this->assertTrue(Package::cheapestActiveFor($this->game->id, 86, null)->is($pg1));
    }

    public function test_inside_the_cutoff_the_sibling_wins_on_every_channel(): void
    {
        [$pg1, $pg2] = $this->pair();
        $this->atWib('23:50');

        $this->assertTrue(Package::cheapestActiveFor($this->game->id, 86, null)->is($pg2), 'reseller API and bot resolve');
        $this->assertTrue(Package::dedupeActivePerGame(Package::query()->get())->sole()->is($pg2), 'reseller listing');
        $this->assertSame('ML-86', app(ResellerCatalogService::class)->listAvailable()->sole()['code']);
        $this->assertSame($pg2->id, app(ResellerCatalogService::class)->listAvailable()->sole()['package']->id);

        $listed = $this->getJson('/api/catalog/games/mlbb/packages')->assertOk()->json();
        $this->assertSame([$pg2->id], array_column($listed, 'id'), 'storefront listing');
        $this->assertTrue($pg1->fresh()->is_active, 'a cutoff never switches a package off');
    }

    public function test_the_buffer_moves_the_pick_five_minutes_early(): void
    {
        [$pg1, $pg2] = $this->pair();

        $this->atWib('23:39');
        $this->assertTrue(Package::cheapestActiveFor($this->game->id, 86, null)->is($pg1));

        $this->atWib('23:40');
        $this->assertTrue(Package::cheapestActiveFor($this->game->id, 86, null)->is($pg2));
    }

    public function test_when_every_sibling_is_in_cutoff_the_cheapest_still_sells(): void
    {
        $pg1 = $this->package('ML86_PG1', 1000, [1425, 15]);
        $this->package('ML86_PG2', 1010, [1380, 300]);
        $this->atWib('23:50');

        $this->assertTrue(Package::cheapestActiveFor($this->game->id, 86, null)->is($pg1));
        $this->assertCount(1, $this->getJson('/api/catalog/games/mlbb/packages')->assertOk()->json());
    }

    public function test_price_from_follows_the_package_the_listing_shows(): void
    {
        $this->pair();

        $this->atWib('22:00');
        $before = collect($this->getJson('/api/catalog/games')->json())->firstWhere('slug', 'mlbb')['price_from_money']['minor'];

        $this->atWib('23:50');
        $this->flushCatalogCache();
        $during = collect($this->getJson('/api/catalog/games')->json())->firstWhere('slug', 'mlbb')['price_from_money']['minor'];

        $this->assertGreaterThan($before, $during);
    }

    public function test_a_combo_is_in_cutoff_when_any_component_is_and_reports_when_it_ends(): void
    {
        [$pg1, $pg2] = $this->pair();
        $combo = Package::query()->create([
            'game_id' => $this->game->id, 'name' => 'Combo', 'is_combo' => true,
            'cost_price' => 2010, 'standard_selling_price' => 2300, 'is_active' => true,
        ]);
        DB::table('package_components')->insert([
            ['combo_package_id' => $combo->id, 'component_package_id' => $pg1->id, 'quantity' => 1, 'sort_order' => 1],
            ['combo_package_id' => $combo->id, 'component_package_id' => $pg2->id, 'quantity' => 1, 'sort_order' => 2],
        ]);
        $this->atWib('23:50');

        $snapshot = app(PackageAvailability::class)->snapshot(collect([$combo, $pg2]));

        $this->assertTrue($snapshot->inCutoff($combo));
        $this->assertFalse($snapshot->inCutoff($pg2));
        // 00:15 WIB on 23 Nov, sent as UTC; shown as 01:15 MYT.
        $this->assertSame('2026-11-22T17:15:00+00:00', $snapshot->availableAt($combo)->toIso8601String());
    }

    /** Decision 6: the reseller pick (by cost) and the storefront pick (by selling price) agree per group. */
    public function test_the_cost_and_selling_price_picks_choose_the_same_package(): void
    {
        $this->package('ML86_PG1', 1000, [1425, 15]);
        $this->package('ML86_PG2', 1010);
        $this->package('ML86_PG3', 1005);

        foreach (['22:00', '23:50'] as $time) {
            $this->atWib($time);
            $this->flushCatalogCache();
            $storefront = $this->getJson('/api/catalog/games/mlbb/packages')->json('0.id');

            $this->assertSame(Package::cheapestActiveFor($this->game->id, 86, null)->id, $storefront, "at {$time} WIB");
        }
    }

    private function flushCatalogCache(): void
    {
        cache()->flush();
    }
}
