<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 decision 16 (PR 7-prep C5): since PR 5b a membership's quota and
 * its debits are held in the membership's own currency, so they are named
 * `*_minor`, never `*_sen`. A plain rename: no value changes. One step, not
 * expand-contract: a request on the old release during the deploy fails on
 * the missing column instead of leaving a second copy to drift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->renameColumn('quota_remaining_sen', 'quota_remaining_minor');
        });

        Schema::table('membership_quota_debits', function (Blueprint $table) {
            $table->renameColumn('amount_sen', 'amount_minor');
            $table->renameColumn('restored_amount_sen', 'restored_amount_minor');
        });
    }

    public function down(): void
    {
        Schema::table('membership_quota_debits', function (Blueprint $table) {
            $table->renameColumn('amount_minor', 'amount_sen');
            $table->renameColumn('restored_amount_minor', 'restored_amount_sen');
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->renameColumn('quota_remaining_minor', 'quota_remaining_sen');
        });
    }
};
