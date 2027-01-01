import { apiFetch } from "@/lib/api-client";

/** ADR-146: mirrors backend SellerOptimizerController. Live saves Auto and Trusted-list games (Phase 2). */
export type OptimizerMode = "off" | "dry_run" | "live";
export type SellerPolicy = "auto" | "trusted" | "manual";

export interface OptimizerGame {
  id: number;
  name: string;
  skus: number;
  policy: SellerPolicy;
  trusted_sellers: string[];
}

export interface OptimizerPin {
  id: number;
  sku: string;
  note: string;
  created_at: string;
}

/** ADR-146 2026-12-10 addendum: a Chrome that relays the optimizer's panel calls. */
export interface RelayDevice {
  id: number;
  name: string;
  /** The pinned panel tab: ready, at the login page, or at a Cloudflare check. Null until it first checks in. */
  state: "ready" | "login" | "challenge" | null;
  extension_version: string | null;
  last_seen_at: string | null;
  online: boolean;
}

export interface OptimizerRun {
  id: number;
  mode: "dry_run" | "live";
  /** schedule, or admin for Run now. */
  trigger: "schedule" | "admin";
  /** The Digiflazz group a Run now was narrowed to; null is every SKU. */
  scope: string | null;
  status: "queued" | "running" | "completed" | "stopped" | "session_expired";
  stop_reason: string | null;
  skus_read: number;
  switches: number;
  skips: number;
  price_mismatches: number;
  /** Every suggestion of the run, saved or not. */
  estimated_monthly_saving_sen: number | null;
  /** Live only: the saves the panel accepted. */
  saved_monthly_saving_sen: number | null;
  started_at: string;
  finished_at: string | null;
}

export interface OptimizerState {
  mode: OptimizerMode;
  rise_cap_pct: number;
  /** The extension version this server expects; an older one shows as outdated. */
  extension_version: string;
  devices: RelayDevice[];
  schedule: string;
  /** What Run now can be narrowed to, in Digiflazz's own grouping: a category, then its games. */
  run_scopes: { value: string; skus: number; category: boolean }[];
  last_run: Pick<OptimizerRun, "id" | "status" | "stop_reason" | "started_at" | "finished_at"> | null;
  games: OptimizerGame[];
  pins: OptimizerPin[];
}

export type DecisionAction = "switch" | "skip" | "mismatch";

export interface OptimizerDecision {
  id: number;
  sku: string;
  action: DecisionAction;
  reason: string;
  from_seller: string | null;
  from_price_idr: number | null;
  to_seller: string | null;
  to_price_idr: number | null;
  pricelist_price_idr: number | null;
  units_30d: number;
  estimated_monthly_saving_sen: number | null;
  outcome: DecisionOutcome;
  game: { id: number; name: string } | null;
}

export type DecisionOutcome = "dry_run" | "saved" | "accepted" | "rejected" | "stale" | "not_applied" | "deferred";

/** What happened to a switch in a Live run; `dry_run` is a suggestion that was not saved. */
export const OUTCOME_LABELS: Record<DecisionOutcome, { label: string; severity: "success" | "info" | "warn" | "danger" | "secondary" }> = {
  dry_run: { label: "Not saved", severity: "secondary" },
  saved: { label: "Saved, not checked", severity: "info" },
  accepted: { label: "Saved", severity: "success" },
  rejected: { label: "Refused by panel", severity: "danger" },
  stale: { label: "Price moved, skipped", severity: "warn" },
  not_applied: { label: "Panel did not apply", severity: "danger" },
  deferred: { label: "Out of time, next run", severity: "warn" },
};

const BASE = "/api/middleware/seller-optimizer";

export const getOptimizer = () => apiFetch<OptimizerState>(BASE);

export const saveOptimizerSettings = (body: { mode: OptimizerMode; rise_cap_pct: number }) =>
  apiFetch<OptimizerState>(`${BASE}/settings`, { method: "PUT", body });

export const saveGamePolicy = (gameId: number, policy: SellerPolicy, trustedSellers: string[]) =>
  apiFetch<OptimizerState>(`${BASE}/games/${gameId}/policy`, { method: "PUT", body: { policy, trusted_sellers: trustedSellers } });

export const listGameSellers = (gameId: number) => apiFetch<string[]>(`${BASE}/games/${gameId}/sellers`);

export const addPin = (sku: string, note: string) => apiFetch<OptimizerState>(`${BASE}/pins`, { method: "POST", body: { sku, note } });

export const removePin = (pinId: number) => apiFetch<OptimizerState>(`${BASE}/pins/${pinId}`, { method: "DELETE" });

/** The token is in this answer only; the server keeps its hash. */
export const addDevice = (name: string) => apiFetch<{ id: number; name: string; token: string }>(`${BASE}/devices`, { method: "POST", body: { name } });

export const removeDevice = (deviceId: number) => apiFetch<OptimizerState>(`${BASE}/devices/${deviceId}`, { method: "DELETE" });

export const listRuns = () => apiFetch<OptimizerRun[]>(`${BASE}/runs`);

/** Queues a run in the current mode (a Dry run when Off); the backend starts it once a Chrome is ready. */
export const runNow = (scope: string | null) => apiFetch<OptimizerRun>(`${BASE}/runs`, { method: "POST", body: { scope } });

export const listDecisions = (runId: number, action: DecisionAction) =>
  apiFetch<OptimizerDecision[]>(`${BASE}/runs/${runId}/decisions?action=${action}`);

/** Plain words for each reason the backend records. */
export const REASON_LABELS: Record<string, string> = {
  cheaper: "Cheaper seller",
  pair_order: "Its pair code took this seller; next cheapest",
  swap_needs_third_seller: "Swap needs a third seller (none can serve)",
  current_unavailable: "Current seller can't serve",
  current_untrusted: "Current seller not on the trusted list",
  rise_cap: "Replacement over the rise cap",
  no_seller_available: "No seller available",
  no_trusted_available: "No trusted seller available",
  pinned_unavailable: "Pinned, and its seller can't serve",
  not_offered: "Seller not offered for this code",
  price_differs: "Panel price differs from the price list",
  not_in_pricelist: "Not in the last price sync",
};

export const formatIdr = (value: number | null) => (value === null ? "—" : `Rp ${value.toLocaleString("id-ID")}`);

export const formatRm = (sen: number | null) =>
  sen === null ? "—" : `${sen < 0 ? "−" : ""}RM ${(Math.abs(sen) / 100).toLocaleString("en-MY", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
