<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-04 addendum, decision 24: a settlement and each of its
     * rows carry their gateway, and a row carries `payment_ref`, our match
     * key, apart from the gateway's own `transaction_id`. Every existing row
     * is CHIP (the only gateway so far), and CHIP's match key is its
     * purchase id, the `transaction_id` itself. Row uniqueness becomes
     * `(gateway, transaction_id)`. The table keeps its name (ADR-022
     * 2026-12-05 addendum).
     */
    public function up(): void
    {
        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->string('gateway')->nullable()->after('id');
        });
        DB::table('payment_settlements')->update(['gateway' => 'chip']);
        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->string('gateway')->nullable(false)->change();
        });

        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->string('gateway')->nullable()->after('id');
            $table->string('payment_ref')->nullable()->after('transaction_id');
        });
        DB::table('chip_settled_transactions')->update(['gateway' => 'chip', 'payment_ref' => DB::raw('transaction_id')]);
        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->string('gateway')->nullable(false)->change();
            $table->string('payment_ref')->nullable(false)->change();
            $table->dropUnique(['transaction_id']);
            $table->unique(['gateway', 'transaction_id']);
            $table->index(['gateway', 'payment_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('chip_settled_transactions', function (Blueprint $table) {
            $table->dropIndex(['gateway', 'payment_ref']);
            $table->dropUnique(['gateway', 'transaction_id']);
            $table->unique('transaction_id');
            $table->dropColumn(['gateway', 'payment_ref']);
        });
        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->dropColumn('gateway');
        });
    }
};
