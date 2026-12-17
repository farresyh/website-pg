<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-140 2026-12-17 addendum, decision 1: a game's content per locale. The
 * Malay content on `games` moves here as `ms`, copied as it is: `INSERT …
 * SELECT` moves the raw JSON FAQ untouched (no double encoding) and keeps
 * `published_at`, so no sitemap `lastmod` moves. The `games.content_*` columns
 * are dropped in a later release: the old code still reads them during a
 * zero-downtime deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_contents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 8);
            $table->text('summary')->nullable();
            $table->text('about')->nullable();
            $table->json('faq')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['game_id', 'locale']);
        });

        DB::table('game_contents')->insertUsing(
            ['game_id', 'locale', 'summary', 'about', 'faq', 'published_at', 'created_at', 'updated_at'],
            DB::table('games')
                ->select(['id', DB::raw("'ms'"), 'content_summary', 'content_about', 'content_faq', 'content_published_at', 'created_at', 'updated_at'])
                ->where(fn ($query) => $query
                    ->whereNotNull('content_published_at')
                    ->orWhere('content_summary', '<>', '')
                    ->orWhere('content_about', '<>', '')
                    ->orWhereNotNull('content_faq')),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('game_contents');
    }
};
