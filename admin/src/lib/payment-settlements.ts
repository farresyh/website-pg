import { apiFetch, apiUpload, apiDownload } from "@/lib/api-client";
import { formatCharge } from "@/lib/money";

/** Plain Laravel `LengthAwarePaginator` JSON shape — mirrors `OrderPage` (`lib/orders.ts`). */
export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

/**
 * ADR-110 PR-B, fills ADR-083 decision 7 — Payment Settlements (one tab per gateway since ADR-022's 2026-12-05 review). `status`
 * is fully computed at ingest (a per-transaction gross comparison
 * between `matched_*` — this platform's own records, summed ONLY over
 * the transactions this settlement actually matched — and `file_*`,
 * CHIP's own reported totals) — never admin-typed, per this ADR's own
 * same-day "automatic reconciliation" addendum.
 * `actual_bank_amount_sen` is a purely optional founder annotation
 * (no cadence, never drives `status`).
 */
export interface PaymentSettlement {
  id: number;
  gateway: string;
  date_from: string;
  date_to: string;
  matched_gross_sen: number;
  matched_fee_sen: number;
  matched_net_sen: number;
  file_gross_sen: number;
  file_fee_sen: number;
  file_net_sen: number;
  actual_bank_amount_sen: number | null;
  /** `accepted`: a difference the founder accepted with a note (ADR-022 2026-12-10 addendum, decision 8). */
  status: "pending" | "matched" | "variance" | "accepted";
  variance_note: string | null;
  /** What the gateway paid beyond its rows' net (a waived fee, a payment we don't hold); booked as gain/loss. */
  adjustment_sen: number;
  /** A synced payout's own dates: the gateway's `arrival_date`, and the bank statement's date when the founder confirmed it. */
  arrival_date: string | null;
  bank_credited_on: string | null;
  accepted_at: string | null;
  accept_note: string | null;
  original_filename: string;
  /** §16 item 120: the kept original .xlsx — null only on a settlement uploaded before files were kept, until its original is attached. */
  file_path: string | null;
  created_at: string;
}

export interface SettledTransaction {
  id: number;
  transaction_id: string;
  matched_type: "order" | "membership_checkout_attempt" | "wallet_topup_attempt" | null;
  matched_id: number | null;
  /** Our own gross for the matched record, in MYR — null when unmatched. */
  local_gross_sen: number | null;
  /** What the gateway settled, in MYR (for a foreign charge, its converted amount; ADR-154 decision 15). */
  amount_sen: number;
  /** What the payer was charged, in its own currency. */
  charge_currency: string;
  charge_amount_minor: number | null;
  /** The matched record's expected charge when the row was written; null when unmatched. */
  local_charge_currency: string | null;
  local_charge_minor: number | null;
  /** The backend's one amount check (charge against charge). Never compare amounts here. */
  gross_mismatch: boolean;
  fee_sen: number;
  /** ADR-127 F2: the fee CHIP reported when the payment was confirmed; null if not reported. Compare to `fee_sen`. */
  reported_fee_sen: number | null;
  net_amount_sen: number;
  acquirer: string;
  settled_on: string;
}

/** A foreign row's charge beside its ringgit (`SGD 3.36 →`), or null for a ringgit row. */
export function foreignCharge(t: SettledTransaction): string | null {
  return t.charge_currency === "MYR" ? null : `${formatCharge(t.charge_amount_minor ?? 0, t.charge_currency)} →`;
}

/** A CHIP-paid record in this window that has never appeared in ANY settlement file uploaded to date — recomputed live, never a stale snapshot. */
export interface PaidButNotSettledRow {
  reference: string;
  amount_sen: number;
}

/** ADR-110 PR-B addendum — a re-uploaded or date-overlapping file never double-counts; this is what makes that visible. */
export interface SettlementIngestResult {
  settlement: PaymentSettlement;
  newly_matched_count: number;
  newly_unmatched_count: number;
  already_reconciled_skipped_count: number;
  unmatched_transaction_ids: string[];
  /** The first of them; `paid_but_not_settled_total` counts all. */
  paid_but_not_settled: PaidButNotSettledRow[];
  paid_but_not_settled_total: number;
}

/** ADR-022 2026-12-05 review, decisions 1 and 7: one tab per gateway; `upload` tabs take a file, `sync` tabs are read from the gateway. */
export interface SettlementGateway {
  key: string;
  name: string;
  settlement_source: "upload" | "sync";
}

export function listPaymentSettlements(gateway: string, page = 1, status?: PaymentSettlement["status"]) {
  return apiFetch<
    Paginated<PaymentSettlement> & {
      gateways: SettlementGateway[];
      /** ADR-083 2026-12-07 addendum: every settlement of the gateway, whatever `status` narrows the list to. */
      status_counts: Record<PaymentSettlement["status"], number>;
      /** The latest day any of the gateway's settlements covers, or null before the first. */
      latest_to: string | null;
    }
  >(`/api/accounting/settlements?gateway=${encodeURIComponent(gateway)}&page=${page}${status ? `&status=${status}` : ""}`);
}

export function getPaymentSettlement(id: number, transactionsPage = 1, waitingPage = 1) {
  return apiFetch<{
    settlement: PaymentSettlement;
    /** ADR-022 2026-12-05 review, decision 7: the gateway's name for people. */
    gateway_name: string;
    /** ADR-022 2026-12-10 addendum: `sync` payouts are read from the gateway, so there is no file to attach. */
    settlement_source: SettlementGateway["settlement_source"];
    transactions: Paginated<SettledTransaction>;
    /** One page of them (`waitingPage`). */
    paid_but_not_settled: PaidButNotSettledRow[];
    paid_but_not_settled_total: number;
    paid_but_not_settled_last_page: number;
    /** ADR-135 decision 12: ids of this settlement's transactions whose record here is not paid, worked out live. */
    settled_but_unpaid: number[];
    /** ADR-022 2026-12-29 addendum: ids of this settlement's transactions whose payment has another settled row, here or in another settlement. */
    settled_twice: number[];
  }>(`/api/accounting/settlements/${id}?page=${transactionsPage}&waiting_page=${waitingPage}`);
}

/** ADR-135 decision 13: what Re-check with CHIP did. `applied`, `flagged_for_review` and `already_paid` mean the record is paid now. */
export interface SettlementRecheckResult {
  outcome: "applied" | "applied_to_closed_account" | "flagged_for_review" | "already_paid" | "amount_mismatch" | "not_paid_at_chip" | "chip_unreachable";
  message: string;
}

/** ADR-135 decision 13: asks CHIP and records the payment through the record's own paid seam (super_admin, step-up). */
export function recheckSettledTransaction(transactionId: number) {
  return apiFetch<SettlementRecheckResult>(`/api/accounting/settlements/transactions/${transactionId}/recheck`, { method: "POST" });
}

export function uploadPaymentSettlement(file: File) {
  const formData = new FormData();
  formData.append("file", file);

  return apiUpload<SettlementIngestResult>("/api/accounting/settlements", formData);
}

/** §16 item 120: the original CHIP file, under the name it was uploaded with. */
export async function downloadSettlementFile(settlement: PaymentSettlement): Promise<void> {
  await apiDownload(`/api/accounting/settlements/${settlement.id}/file`, settlement.original_filename);
}

/** §16 item 120: attach the original to a settlement uploaded before files were kept — refused unless its dates and totals match exactly. */
export function attachSettlementFile(id: number, file: File) {
  const formData = new FormData();
  formData.append("file", file);

  return apiUpload<PaymentSettlement>(`/api/accounting/settlements/${id}/file`, formData);
}

/** ADR-110 PR-B addendum — a purely optional founder annotation, no cadence, never touches `status` (computed, read-only). */
export interface UpdatePaymentSettlementValues {
  actual_bank_amount_sen?: number;
  variance_note?: string;
}

export function updatePaymentSettlement(id: number, values: UpdatePaymentSettlementValues) {
  return apiFetch<PaymentSettlement>(`/api/accounting/settlements/${id}`, { method: "PATCH", body: values });
}

/** 2026-09-28 addendum — a matched CHIP transaction as returned by the cross-window date-range view, carrying its parent upload window for a "View Window" link. */
export interface SettledTransactionWithWindow extends SettledTransaction {
  payment_settlement: { id: number; date_from: string; date_to: string };
}

export interface SettlementDateRangeFilters {
  gateway?: string;
  from?: string;
  to?: string;
  page?: number;
  per_page?: number;
}

/**
 * 2026-09-28 addendum — CHIP Settlement's cross-window date-range view:
 * matched transactions across every upload window whose `settled_on`
 * falls inside `from`/`to`, not one window's own drill-down. No
 * double-count risk — `chip_settled_transactions.transaction_id` is
 * already unique-dedup'd at ingest (ADR-110).
 */
export function getSettlementTransactionsByDateRange(filters: SettlementDateRangeFilters = {}) {
  const params = new URLSearchParams();
  if (filters.gateway) params.set("gateway", filters.gateway);
  if (filters.from) params.set("from", filters.from);
  if (filters.to) params.set("to", filters.to);
  if (filters.page) params.set("page", String(filters.page));
  if (filters.per_page) params.set("per_page", String(filters.per_page));
  const qs = params.toString();

  return apiFetch<Paginated<SettledTransactionWithWindow>>(`/api/accounting/settlements/transactions${qs ? `?${qs}` : ""}`);
}

/** ADR-022 2026-12-10 addendum, decisions 3, 11 and 12: one payout as the gateway last reported it. */
export interface GatewayPayout {
  id: number;
  external_id: string;
  currency: string;
  amount_sen: number | null;
  status: string;
  /** The status in the gateway's own words means paid (HitPay `paid`, Curlec `processed`). */
  is_paid: boolean;
  arrival_date: string | null;
  created_at: string | null;
  /** Set once the payout is recorded as a settlement. */
  payment_settlement_id: number | null;
  /** In the month-end window: recorded only when the founder confirms the bank statement's date. */
  needs_bank_date: boolean;
  unrecordable_reason: string | null;
}

export function listGatewayPayouts(gateway: string) {
  return apiFetch<{ last_synced_at: string | null; payouts: GatewayPayout[] }>(`/api/accounting/settlements/payouts?gateway=${encodeURIComponent(gateway)}`);
}

export function syncGatewayPayouts(gateway: string) {
  return apiFetch<unknown>("/api/accounting/settlements/payouts/sync", { method: "POST", body: { gateway } });
}

/** Decision 3: records the payout on the date it is on the bank statement. */
export function confirmPayoutBankDate(payoutId: number, bankDate: string) {
  return apiFetch<unknown>(`/api/accounting/settlements/payouts/${payoutId}/confirm`, { method: "POST", body: { bank_date: bankDate } });
}

/** Decision 8: accept a difference, with a note; refused in a closed month. */
export function acceptPaymentSettlement(id: number, note: string) {
  return apiFetch<PaymentSettlement>(`/api/accounting/settlements/${id}/accept`, { method: "POST", body: { note } });
}

/** Decision 8: Super Admin only, in an open month. */
export function undoAcceptPaymentSettlement(id: number, reason: string) {
  return apiFetch<PaymentSettlement>(`/api/accounting/settlements/${id}/undo-accept`, { method: "POST", body: { reason } });
}
