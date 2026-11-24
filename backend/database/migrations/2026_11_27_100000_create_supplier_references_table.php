<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-102 2026-11-24 addendum: every reference sent to a supplier, kept after
 * the order or combo leg moves on to a fresh one, so a late result on a
 * superseded reference still finds its order. Append-only; written only by
 * `SupplierReference::register()`.
 *
 * Decision 8 (F2): the references current at release are copied from the
 * order and leg columns, so one sent just before the release and superseded
 * after it is still found. Older superseded references (kept only in
 * `order_resend_attempts.supplier_response` JSON) are left as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained();
            $table->string('reference');
            // Cascade, as order_resend_attempts: only a sandbox (is_test) order is ever deleted.
            $table->foreignId('order_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('order_delivery_leg_id')->nullable()->index()->constrained()->cascadeOnDelete();
            // The SKU sent with this reference: a resend may since have moved the order to another package.
            $table->string('supplier_product_ref')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['supplier_id', 'reference']);
        });

        $now = now();

        // A combo order's own reference is never sent (its legs carry their own), and it has no supplier_id.
        DB::table('orders')->whereNotNull('reference_number')->whereNotNull('supplier_id')
            ->orderBy('id')
            ->select(['id', 'supplier_id', 'reference_number', 'supplier_product_ref'])
            ->chunk(500, fn ($rows) => DB::table('supplier_references')->insertOrIgnore($rows->map(fn ($r) => [
                'supplier_id' => $r->supplier_id,
                'reference' => $r->reference_number,
                'order_id' => $r->id,
                'order_delivery_leg_id' => null,
                'supplier_product_ref' => $r->supplier_product_ref,
                'created_at' => $now,
            ])->all()));

        DB::table('order_delivery_legs')
            ->leftJoin('packages', 'packages.id', '=', 'order_delivery_legs.component_package_id')
            ->whereNotNull('order_delivery_legs.reference_number')->whereNotNull('order_delivery_legs.supplier_id')
            ->orderBy('order_delivery_legs.id')
            ->select(['order_delivery_legs.id', 'order_delivery_legs.order_id', 'order_delivery_legs.supplier_id', 'order_delivery_legs.reference_number', 'packages.supplier_package_ref'])
            ->chunk(500, fn ($rows) => DB::table('supplier_references')->insertOrIgnore($rows->map(fn ($r) => [
                'supplier_id' => $r->supplier_id,
                'reference' => $r->reference_number,
                'order_id' => $r->order_id,
                'order_delivery_leg_id' => $r->id,
                'supplier_product_ref' => $r->supplier_package_ref,
                'created_at' => $now,
            ])->all()));
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_references');
    }
};
