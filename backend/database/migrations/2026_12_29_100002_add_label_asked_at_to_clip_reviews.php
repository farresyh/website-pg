<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-148 Y26: when a reviewer asked the clipper to turn the disclosure label on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clip_reviews', function (Blueprint $table) {
            $table->timestamp('label_asked_at')->nullable()->after('opened_at');
        });
    }

    public function down(): void
    {
        Schema::table('clip_reviews', function (Blueprint $table) {
            $table->dropColumn('label_asked_at');
        });
    }
};
