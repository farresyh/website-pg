<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-148 Y10: YouTube opens to every clipper by a panel switch; until then only to test clippers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('clip_youtube_open')->default(false)->after('clipper_signups_open');
        });
        Schema::table('clippers', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('clip_youtube_open');
        });
        Schema::table('clippers', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
