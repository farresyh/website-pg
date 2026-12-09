<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-09 addendum, decisions 8 and 25: the accountant's codes and
 * names for the close journal's accounts (only where they differ from the
 * defaults in `ChartOfAccounts`), and the financial year end's month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_code_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('account_key', 64)->unique();
            $table->string('code', 10);
            $table->string('name', 100);
            $table->foreignId('updated_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('financial_year_end_month')->default(12);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('financial_year_end_month');
        });
        Schema::dropIfExists('account_code_overrides');
    }
};
