<?php

namespace Tests\Feature\Services\Sync;

use App\Models\Game;
use App\Models\Package;
use App\Models\PackageReactivationLog;
use App\Models\PriceSyncRun;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Sync\PendingReactivationAutoApprover;
use App\Services\Sync\PendingReactivationFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * ADR-147 decision 15: a package off for `supplier_sync` resells at the
 * first successful sync that sees its product active after the
 * deactivation, once the supplier's minimum wait (default 0) has passed;
 * decision 17's breaker holds a supplier-wide comeback one run.
 */
class PendingReactivationAutoApproverTest extends TestCase
{
    use RefreshDatabase;

    private int $refs = 0;

    /** @return array{0: Supplier, 1: Package} */
    private function pendingPackage(array $supplierOverrides = [], array $productOverrides = [], array $packageOverrides = []): array
    {
        // MYR: an IDR supplier with no recorded deposit is unfunded, which
        // PackageActivation rightly refuses (ADR-015 2026-11-05 addendum).
        $supplier = Supplier::query()->create(array_merge([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'MYR',
        ], $supplierOverrides));

        return [$supplier, $this->pendingFor($supplier, $productOverrides, $packageOverrides)];
    }

    private function pendingFor(Supplier $supplier, array $productOverrides = [], array $packageOverrides = []): Package
    {
        $ref = 'HOK'.(++$this->refs);
        $game = Game::query()->firstOrCreate(['slug' => 'hok-'.$supplier->id], ['name' => 'Honor of Kings']);
        $package = Package::query()->create(array_merge([
            'game_id' => $game->id, 'name' => "{$ref} Tokens", 'cost_price' => 1000, 'standard_selling_price' => 1150,
            'is_active' => false, 'deactivated_reason' => 'supplier_sync', 'deactivated_at' => now()->subHours(3),
            'supplier_id' => $supplier->id, 'supplier_package_ref' => $ref,
        ], $packageOverrides));

        SupplierProduct::query()->create(array_merge([
            'supplier_id' => $supplier->id, 'external_ref' => $package->supplier_package_ref, 'name' => $ref,
            'status_raw' => 'active', 'status_since' => now()->subMinutes(30), 'last_synced_at' => now(),
        ], $productOverrides));

        return $package;
    }

    private function resell(Supplier $supplier, ?int $runId = null): int
    {
        return app(PendingReactivationAutoApprover::class)->run($supplier, $runId, Carbon::now());
    }

    public function test_resells_at_the_first_confirmed_active_sync(): void
    {
        [$supplier, $package] = $this->pendingPackage(productOverrides: ['status_since' => now()]);
        $run = PriceSyncRun::query()->create(['status' => 'running']);

        $this->assertSame(1, $this->resell($supplier, $run->id));

        $package->refresh();
        $this->assertTrue($package->is_active);
        $this->assertNull($package->deactivated_reason);
        $log = PackageReactivationLog::query()->where('package_id', $package->id)->sole();
        $this->assertSame('supplier_confirmed', $log->trigger);
        $this->assertSame($run->id, $log->price_sync_run_id);
    }

    public function test_the_minimum_wait_is_read_from_status_since(): void
    {
        [$supplier, $package] = $this->pendingPackage(
            supplierOverrides: ['api_config' => ['resale_min_wait_minutes' => 60]],
            productOverrides: ['status_since' => now()->subMinutes(59)],
        );

        $this->assertSame(0, $this->resell($supplier));

        $this->travel(1)->minutes();
        $this->assertSame(1, $this->resell($supplier));
        $this->assertTrue($package->fresh()->is_active);
    }

    /** ADR-147: a cutoff never puts a package back on sale on its own. */
    public function test_being_inside_a_cutoff_window_changes_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-09-16 16:30:00', 'UTC')); // 23:30 WIB
        [$supplier, $package] = $this->pendingPackage(productOverrides: [
            'status_raw' => 'inactive', 'cutoff_start' => '23:0', 'cutoff_end' => '1:0', 'cutoff_start_min' => 1380, 'cutoff_end_min' => 60,
        ]);

        $this->assertSame(0, $this->resell($supplier));
        $this->assertFalse($package->fresh()->is_active);
    }

    public function test_a_supplier_product_not_confirmed_active_since_deactivation_is_never_touched(): void
    {
        [$supplier, $package] = $this->pendingPackage(productOverrides: ['last_synced_at' => now()->subHours(4)]);

        $this->assertSame(0, $this->resell($supplier));
        $this->assertFalse($package->fresh()->is_active);
    }

    public function test_scoped_to_the_given_supplier_only(): void
    {
        [$digiflazz, $digiflazzPackage] = $this->pendingPackage();
        [, $gamevionPackage] = $this->pendingPackage(supplierOverrides: ['slug' => 'gamevion']);

        $this->assertSame(1, $this->resell($digiflazz));
        $this->assertTrue($digiflazzPackage->fresh()->is_active);
        $this->assertFalse($gamevionPackage->fresh()->is_active);
    }

    /** ADR-147 decision 16: `external_ref` is unique only per supplier. */
    public function test_one_suppliers_product_never_vouches_for_another_suppliers_package(): void
    {
        $this->pendingPackage();
        $gamevion = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR']);
        $lookalike = $this->pendingFor($gamevion, ['external_ref' => 'HOK1', 'status_raw' => 'inactive'], ['supplier_package_ref' => 'HOK1']);

        $this->assertFalse(app(PendingReactivationFinder::class)->find()->contains(fn (Package $p) => $p->is($lookalike)));
    }

    /** Decision 17: a comeback beyond the breaker's share waits one run unless the previous sync already saw it. */
    public function test_a_supplier_wide_comeback_waits_one_run(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => ['status_breaker_pct' => 10], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'Sellable', 'slug' => 'sellable']);
        foreach (range(1, 18) as $i) {
            Package::query()->create(['game_id' => $game->id, 'name' => "On {$i}", 'cost_price' => 100, 'standard_selling_price' => 115, 'supplier_id' => $supplier->id, 'supplier_package_ref' => "ON{$i}", 'is_active' => true]);
        }
        $syncedAt = Carbon::now();
        $fresh = collect(range(1, 2))->map(fn () => $this->pendingFor($supplier, ['status_since' => $syncedAt]));
        $earlier = $this->pendingFor($supplier, ['status_since' => $syncedAt->copy()->subMinutes(30)]);
        $run = PriceSyncRun::query()->create(['status' => 'running']);

        // 18 sellable → limit 2; 3 comebacks trip it, so only the one seen last run goes.
        $this->assertSame(1, app(PendingReactivationAutoApprover::class)->run($supplier, $run->id, $syncedAt));
        $this->assertTrue($earlier->fresh()->is_active);
        $this->assertFalse($fresh->first()->fresh()->is_active);
        $this->assertSame([['slug' => 'digiflazz', 'direction' => 'on', 'proposed' => 3, 'applied' => 1]], $run->fresh()->stats['status_breaker']);
    }
}
