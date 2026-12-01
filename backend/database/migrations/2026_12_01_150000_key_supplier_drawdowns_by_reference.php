<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-127 2026-12-01 addendum (PRD §16 item 211): one drawdown per supplier
 * transaction, not per order. A delivered order reopened after a late
 * supplier failure is charged again when it is resent, under a new
 * reference; the old key (`reference_type:reference_id`) swallowed that
 * second charge. The key now carries the reference, and covers the
 * reopen's REFUND row the same way (one per reference).
 *
 * Existing drawdowns get the reference of their order or leg: a delivered
 * order's current reference is the one that delivered it, as no order has
 * been reopened before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            $table->string('supplier_reference', 100)->nullable()->after('reference_id');
        });

        DB::table('supplier_ledger_entries')
            ->where('type', 'ORDER_DRAWDOWN')
            ->where('reference_type', 'order')
            ->update(['supplier_reference' => DB::raw('(SELECT reference_number FROM orders WHERE orders.id = supplier_ledger_entries.reference_id)')]);

        DB::table('supplier_ledger_entries')
            ->where('type', 'ORDER_DRAWDOWN')
            ->where('reference_type', 'order_delivery_leg')
            ->update(['supplier_reference' => DB::raw('(SELECT reference_number FROM order_delivery_legs WHERE order_delivery_legs.id = supplier_ledger_entries.reference_id)')]);

        $this->replaceKey("('ORDER_DRAWDOWN','REFUND')", true);
    }

    public function down(): void
    {
        $this->replaceKey("('ORDER_DRAWDOWN')", false);

        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            $table->dropColumn('supplier_reference');
        });
    }

    private function replaceKey(string $types, bool $withReference): void
    {
        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            $table->dropUnique(['drawdown_key']);
        });
        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            $table->dropColumn('drawdown_key');
        });

        // MySQL reads `||` as OR, sqlite has no CONCAT() before 3.44.
        $sqlite = DB::getDriverName() === 'sqlite';
        $key = match (true) {
            $withReference && $sqlite => "type || ':' || reference_type || ':' || reference_id || ':' || COALESCE(supplier_reference, '')",
            $withReference => "CONCAT(type, ':', reference_type, ':', reference_id, ':', COALESCE(supplier_reference, ''))",
            $sqlite => "reference_type || ':' || reference_id",
            default => "CONCAT(reference_type, ':', reference_id)",
        };

        Schema::table('supplier_ledger_entries', function (Blueprint $table) use ($key, $types) {
            $table->string('drawdown_key')->nullable()->virtualAs("CASE WHEN type IN {$types} THEN {$key} END");
        });
        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            $table->unique('drawdown_key');
        });
    }
};
