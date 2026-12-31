<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-151 2026-12-31 addendum, H3: since when an owned brand sends a buyer's
 * hashed email and phone with the Meta and TikTok purchase. Null is off. A
 * time rather than a yes/no, so an order placed before the switch, under the
 * old Privacy Policy, never has its contact sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_credentials', function (Blueprint $table) {
            $table->timestamp('hashed_contact_from')->nullable()->after('tiktok_events_token');
        });
    }

    public function down(): void
    {
        Schema::table('tracking_credentials', function (Blueprint $table) {
            $table->dropColumn('hashed_contact_from');
        });
    }
};
