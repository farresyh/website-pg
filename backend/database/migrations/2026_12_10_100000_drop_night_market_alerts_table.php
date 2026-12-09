<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-068 2026-11-29 addendum, the contract step of item 85's
 * expand–contract: `message_subscriptions` holds every Night Market
 * opt-in since #911, and nothing reads or writes `night_market_alerts`.
 * Checked on prod 2026-12-10: its 5 rows are all in `message_subscriptions`
 * with the same ids, and none changed after the copy, so nothing is left
 * to re-copy. `down()` recreates the empty table, not its rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('night_market_alerts');
    }

    public function down(): void
    {
        (require __DIR__.'/2026_11_29_120000_create_night_market_alerts_table.php')->up();
    }
};
