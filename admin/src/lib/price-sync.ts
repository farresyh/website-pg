import { apiFetch } from "@/lib/api-client";

/**
 * ADR-015: mirrors backend/app/Models/PriceSyncRun.php — one row per
 * SyncSupplierPricesJob run, polled by /middleware/price-sync while
 * `queued`/`running` so the admin panel never blocks on the live
 * Gamevion call itself.
 */
export interface PriceSyncRun {
  id: number;
  // ADR-015 2026-10-17 addendum: `partial` = at least one supplier
  // failed while another synced (listed in stats.failed_suppliers).
  status: "queued" | "running" | "success" | "partial" | "failed";
  triggered_by: string | null;
  started_at: string | null;
  finished_at: string | null;
  created_at: string;
  stats: {
    catalog_total: number;
    catalog_created: number;
    catalog_updated: number;
    price_changed: number;
    deactivated: number;
    // ADR-025 decision #1: absent on any run recorded before this
    // shipped — older Sync History rows simply show nothing for these.
    floor_rejected?: number;
    price_anomalies?: number;
    // ADR-033 addendum decision 3: absent on any run recorded before
    // this shipped, same convention as floor_rejected/price_anomalies
    // above — empty (not absent) on any run that touched only MYR
    // suppliers.
    // ADR-134 decision 15: `rate` is the landed rate every item was priced at (source "deposit pool"); market_rate/spread_pct sit beside it. Runs before ADR-134 carry the market rate in `rate` and neither extra field.
    fx_rates_used?: Array<{ from: string; to: string; rate: number; source: string; market_rate?: number | null; spread_pct?: number | null }>;
    // ADR-015 2026-10-17 addendum: absent on runs recorded before it.
    failed_suppliers?: Array<{ slug: string; error: string }>;
  } | null;
  error_message: string | null;
}

export interface PriceSyncRunPage {
  data: PriceSyncRun[];
  current_page: number;
  last_page: number;
  total: number;
}

/**
 * ADR-016 decision #1: the five Price Sync Center stat cards.
 */
export interface PriceSyncStats {
  total_games: number;
  active_packages: number;
  /** ADR-147 decision 20: packages off for a supplier reason. */
  off_at_supplier_count: number;
  pending_price_change_count: number;
  last_sync_status: PriceSyncRun["status"] | null;
  last_sync_at: string | null;
}

/**
 * ADR-016 decision #1/#2: Sync Details modal — per-game grouped
 * price/cost diffs and deactivations for one run. Deactivations can't
 * be broken down by game for runs from before DeactivationLog existed
 * — those simply render an empty list, not an error.
 */
export interface SyncDetailsGame {
  game: { id: number; name: string } | null;
  price_changes: Array<{
    package: { id: number; name: string; code: number | string | null; is_combo: boolean };
    old_cost_price: number;
    new_cost_price: number;
    old_standard_selling_price: number;
    new_standard_selling_price: number;
  }>;
  deactivated_packages: Array<{ id: number; name: string }>;
}

export interface SyncDetails {
  run: PriceSyncRun;
  games_touched: number;
  games: SyncDetailsGame[];
}

/**
 * ADR-147 decision 20: a package off for a supplier reason (the supplier no
 * longer lists it, is switched off, or is unfunded). It goes back on sale by
 * itself when its supplier path clears, so the only action is Dismiss.
 */
export interface OffAtSupplierPackage {
  id: number;
  name: string;
  supplier_package_ref: string | null;
  game: { id: number; name: string } | null;
  supplier: { id: number; name: string } | null;
  deactivated_reason: "supplier_sync" | "supplier_issue" | "unfunded";
  reason_label: string;
  /** Switched off by us in our own supplier panel, not by the supplier (ADR-147 2026-12-18 addendum). */
  off_in_panel: boolean;
  deactivated_at: string | null;
  /** The supplier's own status for the product at the last sync that saw it. */
  supplier_status: string | null;
  supplier_status_since: string | null;
  /** As the supplier gives it, e.g. "23:0–0:30 WIB"; null when it has none. */
  cutoff: string | null;
}

/**
 * ADR-016 decision #3: "Manually Dismissed Packages" — a package an
 * admin dismissed from "Off at supplier" (ADR-147 decision 20)
 * (`deactivated_reason === 'admin'`), restorable regardless of
 * current live supplier status.
 */
export interface DismissedPackage {
  id: number;
  name: string;
  cost_price: number;
  standard_selling_price: number;
  deactivated_reason: "admin";
  deactivated_at: string;
  /** Null on a combo: it has no supplier of its own (ADR-138). */
  supplier_package_ref: string | null;
  game: { id: number; name: string } | null;
  supplier: { id: number; name: string } | null;
}

export interface DismissedPackagePage {
  data: DismissedPackage[];
  current_page: number;
  last_page: number;
  total: number;
}

export function triggerPriceSync() {
  return apiFetch<PriceSyncRun>("/api/middleware/price-sync", { method: "POST" });
}

export function getPriceSyncRun(runId: number) {
  return apiFetch<PriceSyncRun>(`/api/middleware/price-sync/runs/${runId}`);
}

export function getPriceSyncStats() {
  return apiFetch<PriceSyncStats>("/api/middleware/price-sync/stats");
}

export function listPriceSyncRuns(page = 1) {
  const query = page > 1 ? `?page=${page}` : "";

  return apiFetch<PriceSyncRunPage>(`/api/middleware/price-sync/runs${query}`);
}

export function getPriceSyncRunDetails(runId: number) {
  return apiFetch<SyncDetails>(`/api/middleware/price-sync/runs/${runId}/details`);
}

export function listDismissedPackages(page = 1) {
  const query = page > 1 ? `?page=${page}` : "";

  return apiFetch<DismissedPackagePage>(`/api/middleware/price-sync/dismissed-packages${query}`);
}

export function restoreDismissedPackage(packageId: number) {
  return apiFetch<DismissedPackage>(`/api/middleware/price-sync/dismissed-packages/${packageId}/restore`, {
    method: "PATCH",
  });
}

export function listOffAtSupplier() {
  return apiFetch<OffAtSupplierPackage[]>("/api/middleware/price-sync/off-at-supplier");
}

export function dismissOffAtSupplier(packageId: number) {
  return apiFetch<{ id: number }>(`/api/middleware/price-sync/off-at-supplier/${packageId}/dismiss`, {
    method: "PATCH",
  });
}

export function bulkDismissOffAtSupplier(packageIds: number[]) {
  return apiFetch<{ processed: number }>("/api/middleware/price-sync/off-at-supplier/bulk-dismiss", {
    method: "POST",
    body: { package_ids: packageIds },
  });
}

/**
 * ADR-025 decision #2/#8: a supplier price swing large enough to
 * cross the configured threshold, blocked from being applied until an
 * admin reviews it here.
 */
export interface PendingPriceChange {
  id: number;
  old_cost_price: number;
  proposed_cost_price: number;
  old_standard_selling_price: number;
  proposed_standard_selling_price: number;
  status: "pending" | "approved" | "auto_applied" | "superseded" | "dismissed";
  created_at: string;
  package: {
    id: number;
    name: string;
    supplier_package_ref: string;
    game: { id: number; name: string } | null;
    supplier: { id: number; name: string } | null;
  };
}

export function listPendingPriceChanges() {
  return apiFetch<PendingPriceChange[]>("/api/middleware/price-sync/pending-price-changes");
}

export function approvePendingPriceChange(id: number) {
  return apiFetch<PendingPriceChange>(`/api/middleware/price-sync/pending-price-changes/${id}/approve`, {
    method: "PATCH",
  });
}

export function approveAllPendingPriceChanges(supplierId: number) {
  return apiFetch<{ approved: number }>("/api/middleware/price-sync/pending-price-changes/approve-all", {
    method: "POST",
    body: { supplier_id: supplierId },
  });
}

/**
 * ADR-033 addendum decision 1/2: one row per FX API fetch, generic
 * across any currency pair — the "FX Rate History" section's data.
 */
export interface CurrencyRate {
  id: number;
  from: string;
  to: string;
  rate: number;
  source: string;
  fetched_at: string;
}

export interface CurrencyRatePage {
  data: CurrencyRate[];
  current_page: number;
  last_page: number;
  total: number;
}

export function listCurrencyRates(page = 1) {
  const query = page > 1 ? `?page=${page}` : "";

  return apiFetch<CurrencyRatePage>(`/api/middleware/price-sync/fx-rates${query}`);
}
