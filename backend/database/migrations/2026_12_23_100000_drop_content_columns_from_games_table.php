<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-140 2026-12-17 addendum, decision 1, the contract step. Release #1112
 * copied these columns into `game_contents` as the `ms` set, and since then
 * nothing reads or writes them: the catalog, the admin and the sitemap read
 * `game_contents` only. No view or index touches them.
 *
 * `down()` restores the shape, not the data (the data lives in `game_contents`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['content_summary', 'content_about', 'content_faq', 'content_published_at']);
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->text('content_summary')->nullable();
            $table->text('content_about')->nullable();
            $table->json('content_faq')->nullable();
            $table->timestamp('content_published_at')->nullable();
        });
    }
};
