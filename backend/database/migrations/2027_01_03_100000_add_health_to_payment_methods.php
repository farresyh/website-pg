<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 2026-12-27 addendum: what the system found, kept apart from
 * `is_active`, the founder's switch. `down_since` hides a method that could
 * not start a payment; `failed_checks` counts the failures in a row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->unsignedSmallInteger('failed_checks')->default(0);
            $table->timestamp('down_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn(['failed_checks', 'down_since']);
        });
    }
};
