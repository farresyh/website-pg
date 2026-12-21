import type { JokiCounts } from "@/lib/joki";
import { apiFetch } from "@/lib/api-client";
import type { AttentionItem } from "@/lib/dashboard-briefing";

/**
 * DASH-2 (ADR-045) system health, plus the ADR-104 2026-10-15 `attention`
 * block the Dashboard status strip reads. Mirrors
 * backend/app/Services/Dashboard/DashboardService.php; no calculation here.
 * The Dashboard's business figures come from `@/lib/reports` (one definition).
 */

/**
 * ADR-083 2026-12-04 addendum, decision 5: the supplier's last stored balance
 * reading beside our ledger at the same instant. Null = the supplier is not
 * read (manual, or not configured). `threshold` null = drift not watched.
 */
export interface SupplierLastReading {
  outcome: "compared" | "in_flight" | "moved" | "failed" | null;
  taken_at: string | null;
  reported_balance: number | null;
  ledger_balance: number | null;
  difference: number | null;
  threshold: number | null;
  in_flight: number;
  is_drifted: boolean;
  last_success_at: string | null;
  is_stale: boolean;
}

export interface DashboardHealthSupplier {
  id: number;
  name: string;
  slug: string;
  /**
   * In this supplier's own currency — never assume MYR (Digiflazz is IDR).
   * Polled for an API supplier (null until first polled), the funding
   * ledger for a manual one (ADR-125).
   */
  balance: number | null;
  is_api_backed: boolean;
  is_pay_after: boolean;
  currency: string;
  /** Display-only conversion (CurrencyRateService, cached ~24h). Null when unavailable — never a hardcoded MYR label. */
  balance_myr_equivalent: number | null;
  /** ADR-115 2026-11-05 addendum — below the higher of the floor and the busiest-window forecast (SupplierBufferService). */
  low_balance: boolean;
  reading: SupplierLastReading | null;
  circuit_state: "closed" | "open";
}

/**
 * 2026-09-15 addendum: the one place a supplier's own-currency balance
 * gets formatted for display — both /middleware's dashboard and
 * /admin's System Health render `DashboardHealthSupplier` (same
 * endpoint), and both used to either hardcode "RM" or show a bare
 * unlabeled number regardless of the real currency. Same IDR-has-no-
 * decimals convention `SupplierTransferModal`'s own `formatForeign()`
 * already uses, kept consistent rather than duplicated with drift.
 */
export function formatSupplierBalance(amount: number, currency: string): string {
  const decimals = currency === "IDR" ? 0 : 2;

  return `${currency} ${amount.toLocaleString("en-MY", { minimumFractionDigits: decimals, maximumFractionDigits: decimals })}`;
}

/**
 * ADR-125 decision 18: every supplier balance on screen goes through
 * this. A pay-after supplier below zero is owed money, so it reads
 * "Owed: …" rather than a negative balance.
 */
export function supplierBalanceLabel(balance: number | null, currency: string, isPayAfter: boolean): string {
  if (balance === null) return "—";
  if (isPayAfter && balance < 0) return `Owed: ${formatSupplierBalance(-balance, currency)}`;

  return formatSupplierBalance(balance, currency);
}

/** Null for an MYR supplier: its balance already reads in ringgit (and "Owed" for a pay-after one). */
export function formatMyrEquivalent(amount: number | null, currency: string): string | null {
  if (amount === null || currency === "MYR") return null;

  return `≈ RM ${amount.toFixed(2)}`;
}

export interface ScheduledTaskHealth {
  name: string;
  tier: "critical" | "routine";
  stale: boolean;
  last_ok_at: string | null;
  last_failed_at: string | null;
  last_error: string | null;
  last_runtime_seconds: number | null;
}

export interface DashboardHealth {
  /** ADR-104 2026-10-15 — the status strip: red/amber items count toward needs_action_count, neutral ones don't. */
  attention: { items: AttentionItem[]; needs_action_count: number; last_paid_at: string | null };
  suppliers: DashboardHealthSupplier[];
  suppliers_definition: string;
  /** PR-F build addendum decision 5 — last-known OpenWA session.status event, push- not poll-driven. Null = no event has ever arrived (not provisioned/linked), never assumed healthy. */
  openwa_session: { status: string; at: string } | null;
  openwa_cs_session: { status: string; at: string } | null;
  openwa_session_definition: string;
  stuck_orders: { value: number; definition: string };
  /** ADR-126 decision 24: the Joki card (JokiBoard's counts); joki is left out of stuck_orders and Need Action. */
  joki: JokiCounts;
  pending_payments: { value: number; definition: string };
  queue: { pending: number; failed: number; definition: string };
  /** ADR-066 2026-11-08 addendum: `active` is false where OPcache is off (local dev). */
  php_code_cache: { active: boolean; full: boolean; used_mb: number; size_mb: number; hit_rate: number; definition: string };
  /** ADR-122 — per-task scheduler heartbeat; a stale critical task also fails /api/health. */
  scheduled_tasks: { tasks: ScheduledTaskHealth[]; definition: string };
  /**
   * 2026-09-28 addendum — treasury/liquidity check: a reseller's wallet
   * top-up credits them immediately, but the CHIP cash behind it only
   * settles T+1/T+2. total_supplier_balance_myr_equivalent should stay
   * comfortably above reseller_wallet_liability_sen. No alert threshold
   * yet — side-by-side numbers only, revisit once real reseller volume
   * gives a real buffer to tune against.
   */
  reseller_wallet_liability_sen: number;
  total_supplier_balance_myr_equivalent: number;
  reseller_wallet_liability_definition: string;
}


/**
 * ADR-115 2026-12-20 addendum: what a supplier must hold to cover its busiest
 * `cover_hours` (default 24) of the last 60 days, and the urgent level (its
 * busiest `urgent_hours`). Mirrors SupplierBuffer::toArray(); amounts in the
 * supplier's own currency, `*_myr` at the landed rate; times are ISO instants.
 */
export interface SupplierBuffer {
  supplier_id: number;
  name: string;
  currency: string;
  balance: number;
  floor: number | null;
  forecast: number;
  margin_pct: number;
  required: number;
  urgent: number;
  cover_hours: number;
  urgent_hours: number;
  covers_until: string;
  busiest_from: string | null;
  busiest_to: string | null;
  balance_myr: number | null;
  required_myr: number | null;
  urgent_myr: number | null;
  is_short: boolean;
  is_urgent: boolean;
}

/** Only watched suppliers: an active API supplier with a floor or some spend. */
export function getSupplierBuffers() {
  return apiFetch<SupplierBuffer[]>("/api/dashboard/supplier-buffers");
}

export function getDashboardHealth() {
  return apiFetch<DashboardHealth>("/api/dashboard/health");
}
