<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-141 2026-11-27 addendum (item 187 PR 3a): Night Market's settings,
 * brand switch, stored cards, and the order's link to the card it used.
 *
 * `orders.night_market_card_id` is a plain indexed column with no foreign
 * key on purpose: adding one makes sqlite rebuild `orders`, which the
 * llm_report_* views block (backend/AGENTS.md, gotcha 10). The card side
 * holds the real foreign key (`night_market_cards.order_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            // Decision 18: the kill switch. Off until the founder opens it.
            $table->boolean('night_market_enabled')->default(false);
            // Decision 13: the cut range, as permille of the package's markup.
            $table->unsignedSmallInteger('night_market_min_cut_permille')->default(600);
            $table->unsignedSmallInteger('night_market_max_cut_permille')->default(900);
            $table->unsignedSmallInteger('night_market_combo_max_cut_permille')->default(800);
            // Decision 13: the profit floor, in basis points of cost (150 = 1.5%).
            $table->unsignedSmallInteger('night_market_min_profit_bps')->default(150);
            // Decision 10: a package saving less than this at the maximum cut is never dealt.
            $table->unsignedInteger('night_market_min_saving_sen')->default(50);
            // Decision 18: the weekly email alert when the week's total saving passes this.
            $table->unsignedInteger('night_market_alert_saving_sen')->default(10_000);
        });

        Schema::table('affiliates', function (Blueprint $table) {
            // Decision 3: the brand's own switch; Night Market also needs is_owned and the global switch.
            $table->boolean('night_market_enabled')->default(false);
        });

        Schema::create('night_market_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_id')->constrained()->restrictOnDelete();
            // Decision 2: the verified email the card was dealt to.
            $table->string('email', 191);
            // Decision 4: the Friday (Malaysia date) of the card's window.
            $table->date('week_key');
            $table->foreignId('game_id')->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->constrained()->restrictOnDelete();
            // Decision 12: the card stores its cut, never a ringgit price.
            $table->unsignedSmallInteger('cut_permille');
            $table->boolean('is_upsize')->default(false);
            // available → reserved → bought; reserved → available on a full failure; replaced by a reroll.
            $table->string('status', 10)->default('available');
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('revealed_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('bought_at')->nullable();
            $table->timestamps();

            $table->index(['affiliate_id', 'email', 'week_key'], 'nm_cards_brand_email_week_idx');
            $table->index(['affiliate_id', 'week_key', 'package_id'], 'nm_cards_brand_week_package_idx');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('night_market_card_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['night_market_card_id']);
            $table->dropColumn('night_market_card_id');
        });

        Schema::dropIfExists('night_market_cards');

        Schema::table('affiliates', function (Blueprint $table) {
            $table->dropColumn('night_market_enabled');
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn([
                'night_market_enabled',
                'night_market_min_cut_permille',
                'night_market_max_cut_permille',
                'night_market_combo_max_cut_permille',
                'night_market_min_profit_bps',
                'night_market_min_saving_sen',
                'night_market_alert_saving_sen',
            ]);
        });
    }
};
