<?php

namespace App\Services\Supplier;

/**
 * ADR-046 decision 3, extracted (previously a private const duplicated
 * only in intent, not in code, across SupplierController and
 * SupplierServiceProvider — see the fix/supplier-config-guard branch that
 * introduced this class). Single source of truth for which
 * `api_config` keys a supplier driver needs and how each is classified
 * (`text`/`number`/`secret`/`boolean`/`list`). Mirrored (not shared — different
 * language) by the frontend's SUPPLIER_FIELD_DEFINITIONS
 * (admin/src/lib/suppliers.ts); keep both in sync by hand when a
 * supplier's real field shape changes.
 */
final class SupplierConfigSchema
{
    /**
     * Keys an adapter binding (SupplierServiceProvider) reads directly off
     * `$apiConfig[...]` with NO `??` fallback — a key absent from a
     * partially-filled config must be caught before construction.
     * `missingKeys()` / the "fully configured" gate check exactly these.
     */
    private const REQUIRED = [
        // ADR-137: one `gvk_` key for gamevion.cloud.
        'gamevion' => ['base_url' => 'text', 'api_key' => 'secret'],
        'digiflazz' => ['base_url' => 'text', 'username' => 'secret', 'api_key' => 'secret', 'testing' => 'boolean', 'customer_no_separator' => 'text'],
    ];

    /**
     * Keys the edit form renders but that a sync/adapter reads WITH a
     * fallback — their absence never blocks the adapter, so they are
     * NOT part of the "fully configured" gate. ADR-067 decision 2:
     * `digiflazz.category_whitelist` (a `list` — comma-separated in the
     * form, `string[]` in `api_config`; empty/absent = sync every
     * category, unchanged pre-ADR-067 behaviour).
     */
    private const OPTIONAL = [
        // ADR-069 decision 8 — `webhook_secret` is irrelevant to the
        // outbound API (createOrder/checkBalance sign per-endpoint with
        // username+api_key), so it must NOT gate "fully configured" or
        // the adapter binding; it only matters to
        // DigiflazzWebhookController, which hard-rejects when it is
        // absent. `secret`-typed so the redactor + the masked-merge
        // form treat it like any other credential.
        //
        // ADR-069 decision 13 — `low_balance_threshold` (a bare number
        // in the supplier's own balance currency) drives the daily
        // app:refresh-supplier-balances warning + the Dashboard Health
        // chip. Absent = no warning.
        //
        // ADR-083 decision 6 — `drift_threshold` (a bare number, same
        // currency, same "absent = no warning" posture): the max
        // acceptable gap between the polled `balance` and this
        // supplier's own `supplier_ledger_entries` sum before
        // a balance reading flags it (`SupplierBalanceReader`). A funding-ledger concern,
        // not supplier-integration — lives here anyway (not under
        // `/accounting`) because it's compared against the SAME polled
        // `balance` this schema already gates, and the edit form is the
        // one place that number is entered.
        //
        // ADR-083 2026-12-04 addendum, decision 3 — `balance_reading_minutes`
        // (absent = 60, never under 5): how often the supplier's balance is
        // read beside our ledger (Supplier::balanceReadingMinutes()).
        //
        // ADR-015 2026-10-17 addendum — `price_sync_stale_alert_minutes`:
        // CheckPriceSyncStalenessCommand emails admins once this supplier's
        // prices haven't synced for that long. Unlike the two above, absent
        // means the default (90), not off; 0 turns it off.
        //
        // ADR-134 decision 16 — `transfer_spread_min_pct` / `_max_pct`: the
        // band a recorded transfer's rate may sit in against that day's
        // market rate before the admin must confirm it. Absent = −2 / +12.
        //
        // ADR-115 2026-12-20 addendum — `topup_cover_hours` (absent = 24),
        // `urgent_cover_hours` (absent = 6) and `buffer_margin_pct` (absent =
        // 0) size the buffer; `low_balance_threshold` above is its floor.
        //
        // ADR-138 decision 15 — `price_drop_hold_pct` (absent = 30),
        // `price_hold_hours` (absent = 24), `mass_swing_limit` (absent = 10).
        //
        // ADR-147 decision 18 — `cutoff_buffer_minutes` (absent = 5),
        // `resale_min_wait_minutes` (absent = 0), `status_breaker_pct`
        // (absent = 10, 0 = off). Decisions 12 and 14, Digiflazz only (its
        // rc codes drive failover and hold): `hold_cap_minutes` (absent =
        // 120, 0 = never hold), `failover_storefront_floor_sen` (absent = 0),
        // `failover_reseller_floor_pct` (absent = 0.5). Read only through
        // SupplierSyncPolicy.
        //
        // ADR-054 2026-12-28 second addendum: `test_api_key`, Digiflazz's
        // development key. Only the API tester's test order uses it.
        //
        // A `number` field is blank (the default) or numeric; anything
        // else is refused on save (invalidNumberKeys()).
        'digiflazz' => [
            'test_api_key' => 'secret',
            'category_whitelist' => 'list',
            'webhook_secret' => 'secret',
            'low_balance_threshold' => 'number',
            'drift_threshold' => 'number',
            'balance_reading_minutes' => 'number',
            'price_sync_stale_alert_minutes' => 'number',
            'transfer_spread_min_pct' => 'number',
            'transfer_spread_max_pct' => 'number',
            'topup_cover_hours' => 'number',
            'urgent_cover_hours' => 'number',
            'buffer_margin_pct' => 'number',
            'price_drop_hold_pct' => 'number',
            'price_hold_hours' => 'number',
            'mass_swing_limit' => 'number',
            'cutoff_buffer_minutes' => 'number',
            'resale_min_wait_minutes' => 'number',
            'status_breaker_pct' => 'number',
            'hold_cap_minutes' => 'number',
            'failover_storefront_floor_sen' => 'number',
            'failover_reseller_floor_pct' => 'number',
        ],
        // ADR-137 decision 9: `webhook_secret` only authenticates
        // GamevionWebhookController, so it does not gate the adapter.
        // ADR-137 2026-11-05 decision 1: `games`, the codes chosen in the
        // games picker; empty fails the sync with a message, so it is optional.
        'gamevion' => ['games' => 'list', 'webhook_secret' => 'secret', 'low_balance_threshold' => 'number', 'drift_threshold' => 'number', 'balance_reading_minutes' => 'number', 'price_sync_stale_alert_minutes' => 'number', 'transfer_spread_min_pct' => 'number', 'transfer_spread_max_pct' => 'number', 'topup_cover_hours' => 'number', 'urgent_cover_hours' => 'number', 'buffer_margin_pct' => 'number', 'price_drop_hold_pct' => 'number', 'price_hold_hours' => 'number', 'mass_swing_limit' => 'number', 'cutoff_buffer_minutes' => 'number', 'resale_min_wait_minutes' => 'number', 'status_breaker_pct' => 'number'],
        // ADR-125 decisions 2-3: a manual supplier's own settings. Absent
        // `reply_sla_minutes` means the default (Supplier::DEFAULT_MANUAL_SLA_MINUTES).
        'manual' => ['reply_sla_minutes' => 'number'],
    ];

    /**
     * Every field for the edit form + the redactor — required and
     * optional together.
     *
     * @return array<string, string> key => 'text'|'secret'|'boolean'|'list'
     */
    public static function fieldsFor(string $driver): array
    {
        return array_merge(self::REQUIRED[$driver] ?? [], self::OPTIONAL[$driver] ?? []);
    }

    /**
     * Every key an adapter binding (SupplierServiceProvider) reads directly
     * off `$apiConfig[...]` without a `??` fallback — so a key simply
     * absent from a partially-filled config, not just an empty array,
     * is exactly what must be caught before construction, not after.
     * Optional fields (ADR-067) are deliberately excluded.
     *
     * @return list<string> required keys defined for this driver but missing from $config
     */
    public static function missingKeys(string $driver, array $config): array
    {
        return array_values(array_diff(array_keys(self::REQUIRED[$driver] ?? []), array_keys($config)));
    }

    /**
     * Coerce every `list`-type field to a real `string[]` — the edit
     * form may submit it as a raw comma-separated string, and a direct
     * API call could send anything. Trims entries, drops blanks. A
     * value that is neither string nor array becomes `[]` — fail safe
     * to "no filter", never "filter everything out" (ADR-067). Keys not
     * present in $config are left untouched (a partial update must not
     * resurrect a field the caller didn't send).
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function normalizeConfig(string $driver, array $config): array
    {
        foreach (self::fieldsFor($driver) as $key => $type) {
            if (! array_key_exists($key, $config)) {
                continue;
            }

            if ($type === 'list') {
                $value = $config[$key];

                if (is_string($value)) {
                    $value = explode(',', $value);
                }

                $config[$key] = is_array($value)
                    ? array_values(array_filter(array_map('trim', $value), static fn ($v) => $v !== ''))
                    : [];

                continue;
            }

            // ADR-147 decision 18: blank is the default; a number is stored as one.
            if ($type === 'number') {
                $value = is_string($config[$key]) ? trim($config[$key]) : $config[$key];
                $config[$key] = $value === '' || $value === null ? null : (is_numeric($value) ? $value + 0 : $value);

                continue;
            }

            // ADR-069 stress-test Q6 — trim every scalar string value
            // (`text` + `secret`). A paste artifact (trailing newline in
            // `webhook_secret` → every signature 401s; trailing space in
            // `low_balance_threshold` → is_numeric() false → the warning
            // silently never fires) must not survive a save.
            if (is_string($config[$key])) {
                $config[$key] = trim($config[$key]);
            }
        }

        return $config;
    }

    /**
     * ADR-147 decision 18: `number` keys holding something that is neither
     * blank nor numeric, after normalizeConfig(). A typo like "5 min" used
     * to fall silently back to the default.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function invalidNumberKeys(string $driver, array $config): array
    {
        return array_values(array_keys(array_filter(
            self::fieldsFor($driver),
            fn (string $type, string $key) => $type === 'number' && isset($config[$key]) && ! is_int($config[$key]) && ! is_float($config[$key]),
            ARRAY_FILTER_USE_BOTH,
        )));
    }

    /**
     * ADR-046 addendum — whichever key is marked 'boolean' for this
     * driver *is* its sandbox/testing-mode flag, by this codebase's own
     * convention (mirrored by the frontend's SUPPLIER_FIELD_DEFINITIONS).
     * Extracted here (previously private to SupplierController) so
     * ADR-054's Developer API Tester can gate `createOrder` on the same
     * value without duplicating the lookup. Null when a supplier has no
     * such field at all, not false — "unknown" and "definitely
     * production" are different things, and callers gating a real
     * side-effect on this should treat null as "not confirmed sandbox."
     */
    public static function isSandbox(string $driver, array $apiConfig): ?bool
    {
        $booleanKey = array_search('boolean', self::fieldsFor($driver), true);

        if ($booleanKey === false) {
            return null;
        }

        return isset($apiConfig[$booleanKey]) ? (bool) $apiConfig[$booleanKey] : null;
    }
}
