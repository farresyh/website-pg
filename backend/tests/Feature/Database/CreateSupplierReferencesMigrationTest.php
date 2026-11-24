<?php

namespace Tests\Feature\Database;

use App\Models\Game;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierReference;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ADR-102 2026-11-24 addendum, decision 8 (F2): the references current at
 * release are registered, so one superseded after the release is still found.
 * A combo order's own reference (never sent, no supplier) is not.
 */
class CreateSupplierReferencesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registers_every_current_order_and_leg_reference_but_not_a_combo_orders_own(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR']);
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb']);
        $component = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Leg', 'denomination' => 86, 'cost_price' => 500,
            'standard_selling_price' => 600, 'markup_percent' => 20, 'supplier_id' => $supplier->id, 'supplier_package_ref' => 'ML86',
        ]);
        $base = [
            'placed_via' => 'storefront', 'affiliate_id' => $this->primaryAffiliate()->id, 'customer_email' => 'b@example.com',
            'player_id' => '1', 'cost_price' => 500, 'standard_selling_price' => 600, 'selling_price' => 700, 'transaction_fee' => 0,
            'final_amount' => 700, 'platform_profit' => 100, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Delivered->value,
        ];
        $plain = Order::query()->create($base + ['order_number' => 'O-1', 'reference_number' => 'PG-PLAIN', 'supplier_id' => $supplier->id, 'supplier_product_ref' => 'ML86']);
        Order::query()->create($base + ['order_number' => 'O-2', 'reference_number' => null, 'supplier_id' => $supplier->id]);
        $combo = Order::query()->create($base + ['order_number' => 'O-3', 'reference_number' => 'PG-COMBO', 'supplier_id' => null]);
        $leg = OrderDeliveryLeg::query()->create([
            'order_id' => $combo->id, 'component_package_id' => $component->id, 'supplier_id' => $supplier->id,
            'leg_number' => 1, 'reference_number' => 'PG-COMBO-L1', 'status' => DeliveryStatus::Delivered->value,
        ]);

        Schema::drop('supplier_references');
        $migration = require database_path('migrations/2026_11_27_100000_create_supplier_references_table.php');
        $migration->up();

        $this->assertSame(
            [['PG-PLAIN', $plain->id, null, 'ML86'], ['PG-COMBO-L1', $combo->id, $leg->id, 'ML86']],
            SupplierReference::query()->orderBy('id')->get()
                ->map(fn (SupplierReference $r) => [$r->reference, $r->order_id, $r->order_delivery_leg_id, $r->supplier_product_ref])->all(),
        );
    }
}
