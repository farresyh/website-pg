<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-154 2026-12-16 PR 7b-3 addendum: a region's own SEO text (SG, PH), one
 * platform-wide set per region like Malaysia's on the primary's
 * `affiliate_seo_settings` row (ADR-060 addendum). Malaysia stays there: that
 * table keeps one row per brand, which its tracking-ID readers rely on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_region_texts', function (Blueprint $table) {
            $table->id();
            $table->string('region', 2)->unique();
            $table->string('default_meta_title', 70)->nullable();
            $table->string('default_meta_description', 160)->nullable();
            $table->string('meta_title_template')->nullable();
            $table->string('meta_description_template', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_region_texts');
    }
};
