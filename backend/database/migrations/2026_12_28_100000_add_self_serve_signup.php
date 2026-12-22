<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-133 2026-12-23 addendum (PRD §16 item 234): self-serve reseller sign-up.
 * - `reseller_tiers.self_serve_first_topup_sen`: the tier's fixed first top-up; null = not offered (decision 4).
 * - `wallet_topup_attempts.first_tier_id`: the tier a first top-up pays for; its payment opens the account on it (decisions 6–8).
 * - `partner_applications.self_serve`: the application takes the pay-to-open flow, not the hand approval (decision 13).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reseller_tiers', function (Blueprint $table) {
            $table->unsignedInteger('self_serve_first_topup_sen')->nullable()->after('show_on_price_list');
        });

        Schema::table('wallet_topup_attempts', function (Blueprint $table) {
            $table->foreignId('first_tier_id')->nullable()->after('reseller_id')->constrained('reseller_tiers')->restrictOnDelete();
            $table->index('first_tier_id');
        });

        Schema::table('partner_applications', function (Blueprint $table) {
            $table->boolean('self_serve')->default(false)->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('partner_applications', function (Blueprint $table) {
            $table->dropColumn('self_serve');
        });

        Schema::table('wallet_topup_attempts', function (Blueprint $table) {
            $table->dropForeign(['first_tier_id']);
            $table->dropIndex(['first_tier_id']);
            $table->dropColumn('first_tier_id');
        });

        Schema::table('reseller_tiers', function (Blueprint $table) {
            $table->dropColumn('self_serve_first_topup_sen');
        });
    }
};
