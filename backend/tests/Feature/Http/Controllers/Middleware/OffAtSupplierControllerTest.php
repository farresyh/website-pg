<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-147 decision 20: "Off at supplier" lists every package off for a
 * supplier reason, with Dismiss only (a package resells by itself).
 */
class OffAtSupplierControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
    }

    private function supplier(): Supplier
    {
        return Supplier::query()->create([
            'name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR',
        ]);
    }

    private function game(): Game
    {
        return Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
    }

    private function deactivatedBySync(Supplier $supplier, Game $game, string $ref = 'GV733'): Package
    {
        return Package::query()->create([
            'game_id' => $game->id,
            'name' => '14 Diamond',
            'cost_price' => 1000,
            'standard_selling_price' => 1150,
            'is_active' => false,
            'deactivated_reason' => 'supplier_sync',
            'deactivated_at' => now()->subDay(),
            'supplier_id' => $supplier->id,
            'supplier_package_ref' => $ref,
        ]);
    }

    public function test_index_lists_every_package_off_for_a_supplier_reason_with_its_status_and_cutoff(): void
    {
        $supplier = $this->supplier();
        $game = $this->game();

        $unlisted = $this->deactivatedBySync($supplier, $game, 'GV733');
        SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'external_ref' => 'GV733', 'name' => '14 Diamond', 'status_raw' => 'inactive',
            'status_since' => now()->subHour(), 'cutoff_start' => '23:0', 'cutoff_end' => '0:30', 'cutoff_start_min' => 1380, 'cutoff_end_min' => 30,
            'last_synced_at' => now(),
        ]);
        $unfunded = $this->deactivatedBySync($supplier, $game, 'GV734');
        $unfunded->update(['deactivated_reason' => 'unfunded']);
        $adminOff = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Admin Off', 'cost_price' => 500, 'standard_selling_price' => 575,
            'is_active' => false, 'deactivated_reason' => 'admin', 'deactivated_at' => now(),
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'GV1',
        ]);

        $this->actingAsAdmin();
        $rows = collect($this->getJson('/api/middleware/price-sync/off-at-supplier')->assertOk()->json())->keyBy('id');

        $this->assertEqualsCanonicalizing([$unlisted->id, $unfunded->id], $rows->keys()->all());
        $this->assertFalse($rows->has($adminOff->id));
        $this->assertSame('Not listed as available', $rows[$unlisted->id]['reason_label']);
        $this->assertSame('inactive', $rows[$unlisted->id]['supplier_status']);
        $this->assertSame('23:00–00:30 WIB', $rows[$unlisted->id]['cutoff']);
        $this->assertSame('Supplier has no deposit', $rows[$unfunded->id]['reason_label']);
        $this->assertNull($rows[$unfunded->id]['cutoff']);
        $this->assertArrayNotHasKey('cost_price', $rows[$unlisted->id]);
    }

    /**
     * ADR-147 2026-12-18 addendum: a product we switched off in our own
     * supplier panel is flagged and labelled as ours, and the stat card counts
     * only the supplier's. It keeps `supplier_sync`, so switching it on in
     * the panel resells it at the next sync, as before.
     */
    public function test_a_product_switched_off_in_our_panel_is_flagged_and_left_out_of_the_count(): void
    {
        $supplier = $this->supplier();
        $game = $this->game();
        $sellerOff = $this->deactivatedBySync($supplier, $game, 'GV733');
        $ours = $this->deactivatedBySync($supplier, $game, 'GV734');
        foreach (['GV733' => 'inactive', 'GV734' => 'off_in_panel'] as $ref => $status) {
            SupplierProduct::query()->create(['supplier_id' => $supplier->id, 'external_ref' => $ref, 'name' => $ref, 'status_raw' => $status, 'last_synced_at' => now()]);
        }

        $this->actingAsAdmin();
        $rows = collect($this->getJson('/api/middleware/price-sync/off-at-supplier')->assertOk()->json())->keyBy('id');

        $this->assertFalse($rows[$sellerOff->id]['off_in_panel']);
        $this->assertSame('Not listed as available', $rows[$sellerOff->id]['reason_label']);
        $this->assertTrue($rows[$ours->id]['off_in_panel']);
        $this->assertSame('Switched off in your supplier panel', $rows[$ours->id]['reason_label']);
        $this->assertSame('supplier_sync', $ours->refresh()->deactivated_reason);

        $this->getJson('/api/middleware/price-sync/stats')->assertOk()->assertJsonPath('off_at_supplier_count', 1);
    }

    public function test_approve_is_gone(): void
    {
        $package = $this->deactivatedBySync($this->supplier(), $this->game());
        $this->actingAsAdmin();

        $this->patchJson("/api/middleware/price-sync/off-at-supplier/{$package->id}/approve")->assertNotFound();
        $this->patchJson("/api/middleware/price-sync/pending-reactivations/{$package->id}/approve")->assertNotFound();
    }

    /** An admin's "never sell this on its own again": stays off, restorable from Manually Dismissed. */
    public function test_dismiss_converts_the_reason_to_admin_and_keeps_it_inactive(): void
    {
        $package = $this->deactivatedBySync($this->supplier(), $this->game());
        $this->actingAsAdmin();

        $this->patchJson("/api/middleware/price-sync/off-at-supplier/{$package->id}/dismiss")->assertOk();

        $package->refresh();
        $this->assertFalse($package->is_active);
        $this->assertSame('admin', $package->deactivated_reason);
    }

    public function test_dismiss_rejects_a_package_not_off_at_its_supplier(): void
    {
        $package = Package::query()->create([
            'game_id' => $this->game()->id, 'name' => 'Active One', 'cost_price' => 1000, 'standard_selling_price' => 1150,
            'is_active' => true, 'supplier_id' => $this->supplier()->id, 'supplier_package_ref' => 'GV1',
        ]);
        $this->actingAsAdmin();

        $this->patchJson("/api/middleware/price-sync/off-at-supplier/{$package->id}/dismiss")->assertUnprocessable();
        $this->assertTrue($package->refresh()->is_active);
    }

    public function test_bulk_dismiss_only_touches_packages_off_at_their_supplier(): void
    {
        $supplier = $this->supplier();
        $game = $this->game();
        $first = $this->deactivatedBySync($supplier, $game, 'GV733');
        $second = $this->deactivatedBySync($supplier, $game, 'GV734');
        $active = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Active One', 'cost_price' => 1000, 'standard_selling_price' => 1150,
            'is_active' => true, 'supplier_id' => $supplier->id, 'supplier_package_ref' => 'GV1',
        ]);

        $this->actingAsAdmin();
        $this->postJson('/api/middleware/price-sync/off-at-supplier/bulk-dismiss', ['package_ids' => [$first->id, $second->id, $active->id]])
            ->assertOk()->assertJsonPath('processed', 2);

        $this->assertSame('admin', $first->refresh()->deactivated_reason);
        $this->assertSame('admin', $second->refresh()->deactivated_reason);
        $this->assertTrue($active->refresh()->is_active);
        $this->assertNull($active->deactivated_reason);
    }
}
