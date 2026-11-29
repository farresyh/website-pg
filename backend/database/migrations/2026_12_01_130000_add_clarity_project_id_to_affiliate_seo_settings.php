<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-151 decision 15: an owned brand's Microsoft Clarity project ID. It sits
 * beside the pixel IDs, is edited under Middleware → Tracking (owned brands
 * only), and the public settings endpoint returns it only for an owned brand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_seo_settings', function (Blueprint $table) {
            $table->string('clarity_project_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_seo_settings', function (Blueprint $table) {
            $table->dropColumn('clarity_project_id');
        });
    }
};
