<?php

namespace Tests\Feature\Services\Sync;

use App\Models\DeactivationLog;
use App\Models\Game;
use App\Models\Package;
use App\Models\PackageReactivationLog;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Sync\PendingReactivationAutoApprover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * ADR-100 — PendingReactivationAutoApprover's own decision tree,
 * tested in isolation from the sync job that calls it. Every test
 * sets `pending_reactivation_auto_approve` explicitly (never relies
 * on the real default) so this file stays correct however that
 * default is ever configured.
 */
class PendingReactivationAutoApproverTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{0: Supplier, 1: Package}
     */
    private function pendingPackage(array $supplierOverrides = [], array $productOverrides = [], array $packageOverrides = []): array
    {
        // MYR: an IDR supplier with no recorded deposit is unfunded, which
        // PackageActivation rightly refuses (ADR-015 2026-11-05 addendum).
        $supplier = Supplier::query()->create(array_merge([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'MYR',
        ], $supplierOverrides));
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends-'.$supplier->id]);
        $package = Package::query()->create(array_merge([
            'game_id' => $game->id, 'name' => '16 Tokens', 'cost_price' => 1000, 'standard_selling_price' => 1150,
            'is_active' => false, 'deactivated_reason' => 'supplier_sync', 'deactivated_at' => now()->subHours(3),
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'HOK16',
        ], $packageOverrides));

        SupplierProduct::query()->create(array_merge([
            'supplier_id' => $supplier->id, 'external_ref' => 'HOK16', 'name' => '16 Tokens',
            'status_raw' => 'active', 'last_synced_at' => now(), 'consecutive_active_syncs' => 0,
        ], $productOverrides));

        return [$supplier, $package];
    }

    public function test_config_off_by_default_is_a_no_op(): void
    {
        config(['packages.pending_reactivation_auto_approve' => false]);
        [$supplier, $package] = $this->pendingPackage(productOverrides: ['consecutive_active_syncs' => 5]);

        $approved = app(PendingReactivationAutoApprover::class)->run($supplier, null);

        $this->assertSame(0, $approved);
        $this->assertFalse($package->fresh()->is_active);
        $this->assertSame(0, PackageReactivationLog::query()->count());
    }

    /** ADR-147: a cutoff no longer puts a package back on sale; only the streak does. */
    public function test_being_inside_a_cutoff_window_never_approves_on_its_own(): void
    {
        config(['packages.pending_reactivation_auto_approve' => true]);
        Carbon::setTestNow(Carbon::parse('2026-09-16 16:30:00', 'UTC')); // 23:30 WIB

        [$supplier, $package] = $this->pendingPackage(productOverrides: [
            'cutoff_start' => '23:0', 'cutoff_end' => '1:0', 'cutoff_start_min' => 1380, 'cutoff_end_min' => 60,
            'consecutive_active_syncs' => 0,
        ]);

        $this->assertSame(0, app(PendingReactivationAutoApprover::class)->run($supplier, null));
        $this->assertFalse($package->fresh()->is_active);
    }

    public function test_stability_confirmed_approves_after_the_required_streak(): void
    {
        config([
            'packages.pending_reactivation_auto_approve' => true,
            'packages.reactivation_stability_syncs' => 2,
        ]);
        [$supplier, $package] = $this->pendingPackage(
            supplierOverrides: ['slug' => 'gamevion', 'currency' => 'MYR'],
            productOverrides: ['consecutive_active_syncs' => 2],
        );

        $approved = app(PendingReactivationAutoApprover::class)->run($supplier, null);

        $this->assertSame(1, $approved);
        $this->assertTrue($package->fresh()->is_active);
        $this->assertSame(
            'stability_confirmed',
            PackageReactivationLog::query()->where('package_id', $package->id)->value('trigger'),
        );
    }

    public function test_insufficient_streak_does_not_approve(): void
    {
        config([
            'packages.pending_reactivation_auto_approve' => true,
            'packages.reactivation_stability_syncs' => 2,
        ]);
        [$supplier, $package] = $this->pendingPackage(productOverrides: ['consecutive_active_syncs' => 1]);

        $approved = app(PendingReactivationAutoApprover::class)->run($supplier, null);

        $this->assertSame(0, $approved);
        $this->assertFalse($package->fresh()->is_active);
    }

    /**
     * ADR-100 addendum (2026-09-24) — a package can have flapped any
     * number of times in its past; only the CURRENT streak matters now
     * that the flap-count gate is retired. Regression test for the
     * exact bug found live: Valorant Singapore VP packages stuck
     * despite a long confirmed-active streak, because their (now
     * irrelevant) flap history sat over the old limit.
     */
    public function test_a_long_prior_flap_history_no_longer_blocks_approval_once_the_streak_is_met(): void
    {
        config([
            'packages.pending_reactivation_auto_approve' => true,
            'packages.reactivation_stability_syncs' => 2,
        ]);
        [$supplier, $package] = $this->pendingPackage(productOverrides: ['consecutive_active_syncs' => 5]);

        // 5 historical flaps in the last 14 days — would have blocked
        // approval under the old flap-limit gate.
        for ($i = 0; $i < 5; $i++) {
            Carbon::setTestNow(now()->subDays(1 + $i));
            DeactivationLog::query()->create(['package_id' => $package->id]);
        }
        Carbon::setTestNow();

        $approved = app(PendingReactivationAutoApprover::class)->run($supplier, null);

        $this->assertSame(1, $approved);
        $this->assertTrue($package->fresh()->is_active);
        $this->assertSame(
            'stability_confirmed',
            PackageReactivationLog::query()->where('package_id', $package->id)->value('trigger'),
        );
    }

    public function test_a_supplier_product_not_confirmed_active_since_deactivation_is_never_touched(): void
    {
        config(['packages.pending_reactivation_auto_approve' => true]);

        [$supplier, $package] = $this->pendingPackage(
            productOverrides: ['status_raw' => 'inactive', 'consecutive_active_syncs' => 0],
        );

        $approved = app(PendingReactivationAutoApprover::class)->run($supplier, null);

        $this->assertSame(0, $approved);
        $this->assertFalse($package->fresh()->is_active);
    }

    public function test_scoped_to_the_given_supplier_only(): void
    {
        config([
            'packages.pending_reactivation_auto_approve' => true,
            'packages.reactivation_stability_syncs' => 2,
        ]);

        [$digiflazz, $digiflazzPackage] = $this->pendingPackage(productOverrides: ['consecutive_active_syncs' => 5]);
        [$gamevion, $gamevionPackage] = $this->pendingPackage(
            supplierOverrides: ['slug' => 'gamevion', 'currency' => 'MYR'],
            productOverrides: ['consecutive_active_syncs' => 5],
            packageOverrides: ['supplier_package_ref' => 'GV16'],
        );
        SupplierProduct::query()->where('supplier_id', $gamevion->id)->update(['external_ref' => 'GV16']);

        $approved = app(PendingReactivationAutoApprover::class)->run($digiflazz, null);

        $this->assertSame(1, $approved);
        $this->assertTrue($digiflazzPackage->fresh()->is_active);
        $this->assertFalse($gamevionPackage->fresh()->is_active, 'A different supplier\'s package must not be touched by this run.');
    }
}
