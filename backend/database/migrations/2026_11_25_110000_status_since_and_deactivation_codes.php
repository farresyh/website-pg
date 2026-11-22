<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-147 decisions 15 and 19.
 * - `supplier_products.status_since`: when `status_raw` last changed, written
 *   only by Stage 1. It replaces `consecutive_active_syncs`, a count of runs
 *   that moved whenever the sync interval did. Backfilled from
 *   `last_synced_at`, the latest instant the current status is known at.
 * - `deactivation_logs.code`: why a package went off (`supplier_sync`,
 *   `combo_component_deactivated`, `admin`, ...). `reason` stays the admin's
 *   free text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->timestamp('status_since')->nullable()->after('status_raw');
        });
        DB::table('supplier_products')->update(['status_since' => DB::raw('last_synced_at')]);
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->dropColumn('consecutive_active_syncs');
        });

        Schema::table('deactivation_logs', function (Blueprint $table) {
            $table->string('code', 64)->nullable()->after('package_id');
        });
    }

    public function down(): void
    {
        Schema::table('deactivation_logs', function (Blueprint $table) {
            $table->dropColumn('code');
        });
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->unsignedSmallInteger('consecutive_active_syncs')->default(0);
            $table->dropColumn('status_since');
        });
    }
};
