<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-027 2026-12-07 addendum, decision 3: what a Member order debits from
 * the quota — its member price on a full cover, the remaining quota on a
 * partial one. A plain column (no FK): `orders` is read by the
 * `llm_report_*` views (backend/AGENTS.md gotcha 10). Every existing member
 * order debited its `selling_price`, so that is its backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('member_quota_sen')->nullable();
        });

        DB::table('orders')->whereNotNull('membership_id')->where('pricing_basis', 'member')->update(['member_quota_sen' => DB::raw('selling_price')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('member_quota_sen');
        });
    }
};
