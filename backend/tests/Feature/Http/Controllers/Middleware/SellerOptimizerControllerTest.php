<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\DigiflazzSellerDecision;
use App\Models\DigiflazzSellerRun;
use App\Models\Game;
use App\Models\Package;
use App\Models\Supplier;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-146 decision 24: the optimizer's /middleware page. */
class SellerOptimizerControllerTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'IDR', 'api_config' => ['api_key' => 'k']]);
        $this->game = Game::query()->create(['name' => 'Heartopia', 'slug' => 'heartopia']);
        Package::query()->create(['game_id' => $this->game->id, 'name' => '20', 'cost_price' => 1, 'standard_selling_price' => 2, 'is_active' => true, 'supplier_id' => $this->supplier->id, 'supplier_package_ref' => 'HTP_GB_20_PG1']);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
    }

    /** 2026-11-29 addendum Q13: a game with no policy is Manual, so Live saves nothing the founder hasn't chosen. */
    public function test_it_starts_off_with_every_game_on_manual_and_no_cookie(): void
    {
        $this->getJson('/api/middleware/seller-optimizer')->assertOk()
            ->assertJsonPath('mode', 'off')
            ->assertJsonPath('has_cookie', false)
            ->assertJsonPath('rise_cap_pct', 30)
            ->assertJsonPath('games.0.name', 'Heartopia')
            ->assertJsonPath('games.0.policy', 'manual')
            ->assertJsonPath('games.0.skus', 1);
    }

    public function test_settings_store_the_cookie_write_only_and_keep_the_other_supplier_keys(): void
    {
        $this->putJson('/api/middleware/seller-optimizer/settings', ['mode' => 'dry_run', 'rise_cap_pct' => 25, 'cookie' => " laravel_session=abc \n"])
            ->assertOk()->assertJsonPath('mode', 'dry_run')->assertJsonPath('has_cookie', true)->assertJsonMissing(['laravel_session=abc']);

        // Blank keeps the stored cookie.
        $this->putJson('/api/middleware/seller-optimizer/settings', ['mode' => 'dry_run', 'rise_cap_pct' => 25, 'cookie' => ''])->assertOk();

        $config = $this->supplier->fresh()->api_config;
        $this->assertSame(['k', 'laravel_session=abc', 'dry_run'], [$config['api_key'], $config[SellerOptimizer::COOKIE_KEY], $config[SellerOptimizer::MODE_KEY]]);
        $this->assertEquals(25, $config[SellerOptimizer::RISE_CAP_KEY]);
    }

    public function test_live_is_a_mode_and_an_unknown_one_is_refused(): void
    {
        $this->putJson('/api/middleware/seller-optimizer/settings', ['mode' => 'live', 'rise_cap_pct' => 30])->assertOk()->assertJsonPath('mode', 'live');
        $this->putJson('/api/middleware/seller-optimizer/settings', ['mode' => 'turbo', 'rise_cap_pct' => 30])->assertUnprocessable();
    }

    public function test_run_now_in_live_queues_a_live_run_and_off_a_dry_run(): void
    {
        $this->supplier->update(['api_config' => ['api_key' => 'k', SellerOptimizer::COOKIE_KEY => 'c', SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_LIVE]]);
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertCreated()->assertJsonPath('mode', 'live');

        DigiflazzSellerRun::query()->delete();
        $this->supplier->update(['api_config' => ['api_key' => 'k', SellerOptimizer::COOKIE_KEY => 'c']]);
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertCreated()->assertJsonPath('mode', 'dry_run');
    }

    public function test_a_game_policy_round_trips_and_the_default_removes_it(): void
    {
        $this->putJson("/api/middleware/seller-optimizer/games/{$this->game->id}/policy", ['policy' => 'trusted', 'trusted_sellers' => ['JAWA IMO']])
            ->assertOk()->assertJsonPath('games.0.policy', 'trusted')->assertJsonPath('games.0.trusted_sellers', ['JAWA IMO']);

        $this->putJson("/api/middleware/seller-optimizer/games/{$this->game->id}/policy", ['policy' => 'auto'])
            ->assertOk()->assertJsonPath('games.0.policy', 'auto');
        $this->assertDatabaseCount('digiflazz_seller_policies', 1);

        $this->putJson("/api/middleware/seller-optimizer/games/{$this->game->id}/policy", ['policy' => 'manual'])
            ->assertOk()->assertJsonPath('games.0.policy', 'manual');
        $this->assertDatabaseCount('digiflazz_seller_policies', 0);
    }

    public function test_pins_are_added_once_and_removed(): void
    {
        $this->postJson('/api/middleware/seller-optimizer/pins', ['sku' => 'HTP_GB_20_PG1', 'note' => 'hand-picked'])->assertOk()->assertJsonPath('pins.0.sku', 'HTP_GB_20_PG1');
        $this->postJson('/api/middleware/seller-optimizer/pins', ['sku' => 'HTP_GB_20_PG1', 'note' => 'again'])->assertUnprocessable();

        $id = $this->getJson('/api/middleware/seller-optimizer')->json('pins.0.id');
        $this->deleteJson("/api/middleware/seller-optimizer/pins/{$id}")->assertOk()->assertJsonPath('pins', []);
    }

    public function test_runs_and_their_decisions_filtered_by_action(): void
    {
        $run = DigiflazzSellerRun::query()->create(['mode' => 'dry_run', 'status' => 'completed', 'started_at' => now()]);
        foreach (['switch', 'skip'] as $action) {
            DigiflazzSellerDecision::query()->create(['run_id' => $run->id, 'game_id' => $this->game->id, 'sku' => 'HTP_GB_20_PG1', 'action' => $action, 'reason' => 'x', 'outcome' => 'dry_run']);
        }

        $this->getJson('/api/middleware/seller-optimizer/runs')->assertOk()->assertJsonPath('0.id', $run->id);
        $this->getJson("/api/middleware/seller-optimizer/runs/{$run->id}/decisions?action=switch")->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.action', 'switch')->assertJsonPath('0.game.name', 'Heartopia');
    }

    public function test_a_plain_admin_is_refused(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/middleware/seller-optimizer')->assertForbidden();
    }

    public function test_run_now_queues_one_run_and_needs_a_cookie(): void
    {
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertUnprocessable();

        $this->supplier->update(['api_config' => ['api_key' => 'k', SellerOptimizer::COOKIE_KEY => 'laravel_session=abc']]);
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertCreated()->assertJsonPath('status', 'queued')->assertJsonPath('trigger', 'admin');
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertStatus(409);

        // A run left running or queued for over an hour died; it is closed with a reason and no longer blocks Run now.
        $dead = DigiflazzSellerRun::query()->sole();
        $dead->update(['status' => 'running', 'started_at' => now()->subMinutes(61)]);
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertCreated();
        $this->assertSame(['stopped', 'Did not finish within 60 minutes.'], [$dead->fresh()->status, $dead->fresh()->stop_reason]);

        DigiflazzSellerRun::query()->where('status', 'queued')->update(['started_at' => now()->subMinutes(61)]);
        $this->postJson('/api/middleware/seller-optimizer/runs')->assertCreated();
        $this->assertSame(1, DigiflazzSellerRun::query()->where('status', 'queued')->count());
    }
}
