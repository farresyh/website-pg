<?php

/*
 * GAME-7 (founder revision, 2026-07-25): every Package promoted from
 * Middleware gets this markup applied automatically at creation time
 * (standard_selling_price = cost_price * (1 + markup% / 100)) — admin
 * adjusts individual packages afterward in /admin/games, per-package,
 * not here. Belongs in a real Settings UI eventually (SET-*) —
 * env-configurable here until that exists.
 */

return [
    'default_markup_percent' => (float) env('PACKAGE_DEFAULT_MARKUP_PERCENT', 15),

    // ADR-015 decision #6: the Price Sync cadence, scheduled in
    // App\Console\TaskSchedule. Prod runs 30. ADR-147 made nothing depend
    // on it any more (resale reads `status_since`, a time, not a run count).
    'price_sync_interval_minutes' => (int) env('PRICE_SYNC_INTERVAL_MINUTES', 60),

    // ADR-147 decision 18: the resale, cutoff and breaker settings live per
    // supplier in /middleware (SupplierSyncPolicy), not here.
];
