<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-159 decision 17: ordering in the portal starts closed; one reseller first, then all. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('portal_ordering_open')->default(false);
        });
        Schema::table('resellers', function (Blueprint $table) {
            $table->boolean('portal_ordering_pilot')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', fn (Blueprint $table) => $table->dropColumn('portal_ordering_open'));
        Schema::table('resellers', fn (Blueprint $table) => $table->dropColumn('portal_ordering_pilot'));
    }
};
