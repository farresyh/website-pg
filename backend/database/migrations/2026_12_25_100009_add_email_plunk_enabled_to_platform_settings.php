<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-027 2026-12-19 addendum, decision 4: Settings → Platform, "Send email
 * through Plunk first". Off sends through Resend only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('email_plunk_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('email_plunk_enabled');
        });
    }
};
