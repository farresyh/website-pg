<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 PR 3 (decisions 24, 25, 27; 2026-12-02 addendum F7): a campaign's clip terms, and the
 * KOL's written OK to clip their content. One terms row per campaign. The OK files are
 * append-only: replacing one keeps the old (S22); the newest is the one in force.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_clip_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->unique()->constrained()->restrictOnDelete();
            $table->string('title', 120);
            $table->string('kol_name', 80);
            $table->string('cover_image_url', 500)->nullable();
            $table->text('brief');
            $table->text('must_include')->nullable();
            $table->json('source_links');
            $table->string('hashtag', 50);
            $table->json('platforms');
            // The whole campaign's clip budget (decision 24); never below what has been credited (decision 25).
            $table->unsignedInteger('budget_sen');
            // Per 1,000 verified views, RM1–RM5 (decision 5); frozen on each clip as it enters tracking (decision 28).
            $table->unsignedSmallInteger('rate_per_1k_sen');
            $table->boolean('is_open')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();

            $table->index('created_by');
            $table->index('updated_by');
        });

        Schema::create('campaign_clip_kol_oks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->restrictOnDelete();
            $table->string('path');
            $table->string('original_name', 255);
            // The date the KOL gave the OK (the WhatsApp or email's date), not the upload date.
            $table->date('ok_on');
            $table->foreignId('uploaded_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();

            $table->index('campaign_id');
            $table->index('uploaded_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_clip_kol_oks');
        Schema::dropIfExists('campaign_clip_terms');
    }
};
