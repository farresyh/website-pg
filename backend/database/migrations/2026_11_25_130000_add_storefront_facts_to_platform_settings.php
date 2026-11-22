<?php

use App\Models\PlatformSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-140 2026-11-22 addendum (2): two facts every storefront states, set in
 * Settings → Platform instead of hardcoded in the storefront. `delivery_estimate`
 * replaces the "1–3 minutes" default a game without its own delivery text used
 * to show (`Game::effectiveDeliverySubtext()`); `support_hours` is when the
 * WhatsApp team answers, null until the founder sets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->string('delivery_estimate', 120)->default(PlatformSettings::DEFAULT_DELIVERY_ESTIMATE);
            $table->string('support_hours', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['delivery_estimate', 'support_hours']);
        });
    }
};
