<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The brand logo as customer emails show it: a PNG with the logo on a
     * white circle (ADR-116 2026-12-06 fourth addendum). Gmail flattens a
     * WebP logo's transparency into a white square with jagged edges.
     */
    public function up(): void
    {
        Schema::table('affiliate_branding', function (Blueprint $table) {
            $table->string('email_logo_path')->nullable()->after('logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_branding', function (Blueprint $table) {
            $table->dropColumn('email_logo_path');
        });
    }
};
