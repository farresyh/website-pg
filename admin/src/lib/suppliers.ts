import { apiFetch } from "@/lib/api-client";
import { supplierBalanceLabel } from "@/lib/dashboard";

/**
 * ADR-046 — Supplier Management, trimmed to SUPP-1/CRUD/SUPP-5.
 * `api_config` is never present on the wire (SUPP-5 — backend model
 * keeps it $hidden); `has_credentials` is the only signal this screen
 * ever gets about whether it's set.
 */
export interface Supplier {
  id: number;
  name: string;
  slug: string;
  /** ADR-125 decision 1: the adapter. An API supplier's driver is its slug; every manual supplier is "manual". */
  driver: string;
  /** ADR-125 decision 18: "prepaid" for every API supplier. */
  funding_mode: "prepaid" | "pay_after";
  logo_url: string | null;
  is_active: boolean;
  /** The last API-polled balance. Read display_balance to show a balance. */
  balance: string | null;
  /** False for a manual supplier: no sync, no balance poll, no status check. */
  is_api_backed: boolean;
  /** Polled balance for an API supplier, funding-ledger balance for a manual one (negative = owed). */
  display_balance: number | null;
  currency: string;
  last_tested_at: string | null;
  last_test_result: string | null;
  circuit_state: "closed" | "open";
  /** True the moment ANY api_config key is saved — not the same as ready-to-use, see is_fully_configured. */
  has_credentials: boolean;
  /** Every SupplierConfigSchema key for this slug is present — what the "Configured" badge should actually gate on. */
  is_fully_configured: boolean;
  /** Secret-type keys (per slug) that actually have a value set — never the value itself. Drives each secret field's own badge. */
  configured_secret_keys: string[];
  /** ADR-046 decision 3 — only the non-secret api_config keys (base_url/sandbox/testing/category_whitelist/etc.), pre-fills the Edit form. */
  visible_config: Record<string, string | number | boolean | string[] | null>;
  /** ADR-046 addendum — null when this supplier has no sandbox/testing-mode field at all. */
  is_sandbox: boolean | null;
  reference_counts: {
    packages: number;
    supplier_products: number;
    orders: number;
  };
  /** ADR-138 decision 20: what switching this supplier off takes off sale. */
  on_sale: {
    packages: number;
    combos: number;
  };
}

/**
 * ADR-046 decision 3 — the Edit form's field structure per supplier:
 * "secret" fields are write-only and masked (SUPP-5, never
 * redisplayed by the backend), "text"/"boolean"/"list" fields are
 * plain visible/editable operational config (base_url, sandbox/testing
 * mode, category whitelist). `api_config` itself stays schemaless on
 * the backend — this list is the one place that needs updating when a
 * supplier's real shape is confirmed. Mirror of the backend's
 * SupplierConfigSchema; keep both in sync by hand.
 */
export type SupplierFieldType = "text" | "number" | "boolean" | "secret" | "list" | "games";

export interface SupplierField {
  key: string;
  label: string;
  type: SupplierFieldType;
  /** Format hint shown as the input's placeholder — text/list/boolean fields only; secrets are opaque tokens with no format to hint at. */
  placeholder?: string;
}

export const SUPPLIER_FIELD_DEFINITIONS: Record<string, SupplierField[]> = {
  // ADR-125 decisions 2-3: keyed by driver, so every manual supplier shares this.
  manual: [
    { key: "reply_sla_minutes", label: "Reply SLA (minutes)", type: "number", placeholder: "30 (blank = 30) — a Pending order counts as stuck after this" },
  ],
  gamevion: [
    // ADR-137: gamevion.cloud takes one `gvk_` key; the webhook secret is shown once when the webhook URL is set.
    { key: "base_url", label: "Base URL", type: "text", placeholder: "https://gamevion.cloud (no trailing slash)" },
    { key: "api_key", label: "API Key (gvk_…)", type: "secret" },
    { key: "webhook_secret", label: "Webhook Secret", type: "secret" },
    // ADR-137 2026-11-05 decision 1: the games picker; only these are synced.
    { key: "games", label: "Games to sync", type: "games" },
    // ADR-069 decision 13 + ADR-115 2026-11-05: the buffer's floor, in the
    // supplier's balance currency.
    { key: "low_balance_threshold", label: "Low-balance Floor", type: "number", placeholder: "e.g. 50 (blank = no floor; the busiest window still applies)" },
    // ADR-083 decision 6: max acceptable gap between the supplier's balance
    // and this supplier's own funding-ledger sum, read at one instant, before
    // the Dashboard drift chip lights up. Blank = never checked.
    { key: "drift_threshold", label: "Drift Threshold", type: "number", placeholder: "e.g. 50 (blank = drift never checked)" },
    // ADR-083 2026-12-04 addendum, decision 3: how often the balance is read beside our ledger.
    { key: "balance_reading_minutes", label: "Balance Reading Interval (minutes)", type: "number", placeholder: "60 (blank = 60; at least 5)" },
    // ADR-015 2026-10-17 addendum: email admins when this supplier's prices
    // haven't synced for this many minutes. Blank = 90, 0 = off.
    { key: "price_sync_stale_alert_minutes", label: "Price-sync Stale Alert (minutes)", type: "number", placeholder: "90 (blank = 90; 0 = no alert)" },
    // ADR-134 decision 16: a recorded transfer whose rate sits outside this band against that day's
    // market rate must be confirmed before it saves (it prices the whole catalogue). Blank = −2 / +12.
    { key: "transfer_spread_min_pct", label: "Transfer Spread Min %", type: "number", placeholder: "-2 (blank = -2)" },
    { key: "transfer_spread_max_pct", label: "Transfer Spread Max %", type: "number", placeholder: "12 (blank = 12)" },
    // ADR-115 2026-12-20 addendum: how long the balance must last before a top-up lands, the urgent level, and the margin; Low-balance Floor above is its floor.
    { key: "topup_cover_hours", label: "Buffer Cover (hours)", type: "number", placeholder: "24 (blank = 24; the busiest this many hours of the last 60 days)" },
    { key: "urgent_cover_hours", label: "Urgent Level (hours)", type: "number", placeholder: "6 (blank = 6; a second email below the busiest this many hours)" },
    { key: "buffer_margin_pct", label: "Buffer Margin %", type: "number", placeholder: "0 (blank = 0; added on top of the busiest window)" },
    // ADR-138 decision 15: a drop this big is held at the old cost until it has stayed low for the hold time; more packages than the limit swinging in one run is treated as bad data.
    { key: "price_drop_hold_pct", label: "Price Drop Hold %", type: "number", placeholder: "30 (blank = 30)" },
    { key: "price_hold_hours", label: "Price Hold Time (hours)", type: "number", placeholder: "24 (blank = 24)" },
    { key: "mass_swing_limit", label: "Mass Swing Limit (packages)", type: "number", placeholder: "10 (blank = 10)" },
    // ADR-147 decision 18: the cutoff buffer, the wait before a package resells, and the status breaker.
    { key: "cutoff_buffer_minutes", label: "Cutoff Buffer (minutes)", type: "number", placeholder: "5 (blank = 5; prefer a sibling this long before a cutoff starts)" },
    { key: "resale_min_wait_minutes", label: "Resale Wait (minutes)", type: "number", placeholder: "0 (blank = 0; resell as soon as the supplier lists it active)" },
    { key: "status_breaker_pct", label: "Status Breaker %", type: "number", placeholder: "10 (blank = 10; 0 = off; more on/off changes than this share wait one sync)" },
  ],
  digiflazz: [
    { key: "base_url", label: "Base URL", type: "text", placeholder: "https://api.digiflazz.com (no trailing slash)" },
    { key: "username", label: "Username", type: "secret" },
    { key: "api_key", label: "API Key", type: "secret" },
    // ADR-054 2026-12-28 second addendum: signs only the API Tester's test order; Digiflazz refuses it with the production key.
    { key: "test_api_key", label: "Development Key (test orders only)", type: "secret" },
    { key: "testing", label: "Testing Mode", type: "boolean" },
    { key: "customer_no_separator", label: "Customer No. Separator", type: "text", placeholder: "| (default — joins player ID and server ID)" },
    // ADR-067 decision 2: Digiflazz's price-list spans Games/Data/Pulsa/PLN/etc.
    // Blank = sync every category into Product Manager.
    { key: "category_whitelist", label: "Category Whitelist", type: "list", placeholder: "Games (comma-separated; blank = sync all categories)" },
    // ADR-069 decision 8: the HMAC-SHA1 secret set in Digiflazz's panel
    // (Atur Koneksi > API > Webhook). Optional for outbound calls;
    // DigiflazzWebhookController rejects every callback until it's set.
    { key: "webhook_secret", label: "Webhook Secret", type: "secret" },
    // ADR-069 decision 13 + ADR-115 2026-11-05: the buffer's floor, in IDR —
    // the email and the Dashboard chip fire below max(floor, busiest window).
    { key: "low_balance_threshold", label: "Low-balance Floor", type: "number", placeholder: "e.g. 10000000 (IDR; blank = no floor; the busiest window still applies)" },
    // ADR-083 decision 6: max acceptable gap (IDR) between the supplier's
    // balance and this supplier's own funding-ledger sum, read at one instant.
    { key: "drift_threshold", label: "Drift Threshold", type: "number", placeholder: "e.g. 50000 (IDR; blank = drift never checked)" },
    // ADR-083 2026-12-04 addendum, decision 3: how often the balance is read beside our ledger.
    { key: "balance_reading_minutes", label: "Balance Reading Interval (minutes)", type: "number", placeholder: "60 (blank = 60; at least 5)" },
    // ADR-015 2026-10-17 addendum: email admins when this supplier's prices
    // haven't synced for this many minutes. Blank = 90, 0 = off.
    { key: "price_sync_stale_alert_minutes", label: "Price-sync Stale Alert (minutes)", type: "number", placeholder: "90 (blank = 90; 0 = no alert)" },
    // ADR-134 decision 16: a recorded transfer whose rate sits outside this band against that day's
    // market rate must be confirmed before it saves (it prices the whole catalogue). Blank = −2 / +12.
    { key: "transfer_spread_min_pct", label: "Transfer Spread Min %", type: "number", placeholder: "-2 (blank = -2)" },
    { key: "transfer_spread_max_pct", label: "Transfer Spread Max %", type: "number", placeholder: "12 (blank = 12)" },
    // ADR-115 2026-12-20 addendum: how long the balance must last before a top-up lands, the urgent level, and the margin; Low-balance Floor above is its floor.
    { key: "topup_cover_hours", label: "Buffer Cover (hours)", type: "number", placeholder: "24 (blank = 24; the busiest this many hours of the last 60 days)" },
    { key: "urgent_cover_hours", label: "Urgent Level (hours)", type: "number", placeholder: "6 (blank = 6; a second email below the busiest this many hours)" },
    { key: "buffer_margin_pct", label: "Buffer Margin %", type: "number", placeholder: "0 (blank = 0; added on top of the busiest window)" },
    // ADR-138 decision 15: a drop this big is held at the old cost until it has stayed low for the hold time; more packages than the limit swinging in one run is treated as bad data.
    { key: "price_drop_hold_pct", label: "Price Drop Hold %", type: "number", placeholder: "30 (blank = 30)" },
    { key: "price_hold_hours", label: "Price Hold Time (hours)", type: "number", placeholder: "24 (blank = 24)" },
    { key: "mass_swing_limit", label: "Mass Swing Limit (packages)", type: "number", placeholder: "10 (blank = 10)" },
    // ADR-147 decision 18: the cutoff buffer, the wait before a package resells, and the status breaker.
    { key: "cutoff_buffer_minutes", label: "Cutoff Buffer (minutes)", type: "number", placeholder: "5 (blank = 5; prefer a sibling this long before a cutoff starts)" },
    { key: "resale_min_wait_minutes", label: "Resale Wait (minutes)", type: "number", placeholder: "0 (blank = 0; resell as soon as the supplier lists it active)" },
    { key: "status_breaker_pct", label: "Status Breaker %", type: "number", placeholder: "10 (blank = 10; 0 = off; more on/off changes than this share wait one sync)" },
    { key: "hold_cap_minutes", label: "Cutoff Hold Cap (minutes)", type: "number", placeholder: "120 (blank = 120; 0 = never hold; rc 58 with no sibling waits for the cutoff to end only if it ends within this)" },
    { key: "failover_storefront_floor_sen", label: "Failover Floor, Storefront (sen)", type: "number", placeholder: "0 (blank = 0; least platform profit an automatic failover may leave on a storefront order)" },
    { key: "failover_reseller_floor_pct", label: "Failover Floor, Reseller %", type: "number", placeholder: "0.5 (blank = 0.5; least platform profit, as a share of the selling price, on a reseller order)" },
  ],
};

/**
 * ADR-069 decision 8 — Digiflazz-only: the inbound webhook is inert
 * until `webhook_secret` is saved. `configured_secret_keys` is the
 * only signal this screen gets about which secrets are actually set.
 */
export function isWebhookConfigured(supplier: Supplier): boolean {
  return supplier.slug !== "digiflazz" || supplier.configured_secret_keys.includes("webhook_secret");
}

/** ADR-125 decision 1: an API driver's slug is set by the backend; only a manual supplier sends its own. */
/** ADR-125 decision 18 — the balance to show for a /middleware/suppliers row. */
export function supplierDisplayBalance(supplier: Supplier): string {
  return supplierBalanceLabel(supplier.display_balance, supplier.currency, !supplier.is_api_backed && supplier.funding_mode === "pay_after");
}

/** ADR-125 decision 1 (+ its 2026-10-17 addendum): a manual supplier's funding mode, in words. */
export function fundingModeLabel(supplier: Pick<Supplier, "is_api_backed" | "funding_mode">): string {
  if (supplier.is_api_backed) return "Prepaid (API)";

  return supplier.funding_mode === "pay_after" ? "Pay after delivery" : "Prepaid";
}

/** ADR-125 decision 1: an API driver's slug is set by the backend; only a manual supplier sends its own. */
export interface CreateSupplierValues {
  name: string;
  driver: string;
  slug?: string;
  currency: string;
  funding_mode: "prepaid" | "pay_after";
  logo_url?: string;
  /** ADR-126 decision 8: a penjoki is a pay-after manual supplier. */
  joki_role?: "penjoki";
}

export interface UpdateSupplierValues {
  name?: string;
  logo_url?: string | null;
  currency?: string;
  funding_mode?: "prepaid" | "pay_after";
  api_config?: Record<string, unknown>;
}

export function listSuppliers() {
  return apiFetch<Supplier[]>("/api/middleware/suppliers");
}

export function listAvailableSupplierDrivers() {
  return apiFetch<string[]>("/api/middleware/suppliers/available-drivers");
}

export function createSupplier(values: CreateSupplierValues) {
  return apiFetch<Supplier>("/api/middleware/suppliers", { method: "POST", body: values });
}

/**
 * ADR-069 decision 11 — after any `api_config` change, the backend
 * runs a `checkBalance()` probe and returns the result, so a
 * silently-broken credential rotation shows up immediately rather than
 * only at the next order.
 */
export interface ConnectionProbe {
  connection_ok: boolean;
  balance: string | number | null;
  error: string | null;
  /** ADR-069 stress-test Q3 — the check was skipped because the breaker is open, not a credential failure. */
  breaker_open?: boolean;
}

export function updateSupplier(supplierId: number, values: UpdateSupplierValues) {
  return apiFetch<Supplier & { connection_probe?: ConnectionProbe }>(
    `/api/middleware/suppliers/${supplierId}`,
    { method: "PUT", body: values },
  );
}

/** ADR-046 decision 5 — the confirm warning itself lives in the caller (this is a plain toggle call). */
export function updateSupplierStatus(supplierId: number, isActive: boolean) {
  return apiFetch<Supplier>(`/api/middleware/suppliers/${supplierId}/status`, {
    method: "PATCH",
    body: { is_active: isActive },
  });
}

export function deleteSupplier(supplierId: number) {
  return apiFetch<null>(`/api/middleware/suppliers/${supplierId}`, { method: "DELETE" });
}

export function refreshSupplierBalance(supplierId: number) {
  return apiFetch<Supplier>(`/api/middleware/suppliers/${supplierId}/refresh-balance`, { method: "POST" });
}

export interface UpdateSupplierPackagesStatusValues {
  is_active: boolean;
  game_id?: number;
  reason?: string;
}

/** ADR-046 decisions 9/10 — "Deactivate All"/"Deactivate by Game" and their paired "Reactivate". */
export function updateSupplierPackagesStatus(
  supplierId: number,
  values: UpdateSupplierPackagesStatusValues,
) {
  return apiFetch<{ updated: number; skipped?: number }>(`/api/middleware/suppliers/${supplierId}/packages/status`, {
    method: "PATCH",
    body: values,
  });
}

/** ADR-137 2026-11-05 decision 1: one `gametopup` game Gamevion offers, for the games picker. */
export interface GamevionGame {
  code: string;
  name: string;
  family: string;
  region: string | null;
}

export function listGamevionGames() {
  return apiFetch<GamevionGame[]>("/api/middleware/suppliers/gamevion/games");
}
