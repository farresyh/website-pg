import { ApiError, apiDownload, apiFetch, apiUpload } from "@/lib/api-client";
import { fetchOrWait, type WaitOptions } from "@/lib/accounting-task";

/** ADR-083 decision 8, fills ADR-110 PR-B — Monthly Accounting Summary journal lines, one period at a time. */
export interface MonthlyAccountingSummary {
  /** ADR-118 V13: before the promo-code discounts; gross − promo = sales_revenue_sen. */
  gross_sales_sen: number;
  promo_discounts_sen: number;
  sales_revenue_sen: number;
  membership_revenue_sen: number;
  /** At funded cost: the deposit's MYR per unit, ADR-083 2026-10-17 addendum. */
  cogs_sen: number;
  /** Information only: COGS at the per-order cost the Transaction Register shows; this + the difference = COGS. */
  cogs_at_order_cost_sen: number;
  cogs_funding_difference_sen: number;
  /** A count, not sen: recognised orders costed at their own cost because a drawdown or a rate was missing. */
  cogs_fallback_order_count: number;
  /** Information only: drawdowns recorded this month whose order is not in this month's COGS. */
  drawdowns_not_in_cogs_sen: number;
  payment_processing_gain_loss_sen: number;
  foreign_exchange_gain_loss_sen: number;
  supplier_prepaid_topup_sen: number;
  pay_after_supplier_payments_sen: number;
  bank_transfer_fees_sen: number;
  affiliate_commission_expense_sen: number;
  affiliate_tier_fees_sen: number;
  voucher_breakage_sen: number;
  supplier_manual_adjustments_sen: number;
  failed_order_credit_issued_sen: number;
  /** ADR-004 2026-11-12 addendum: information only, a liability settled with cash. */
  failed_order_credit_refunded_sen: number;
  /** ADR-139 decision 20: revenue reduction, subtracted from operating profit; an expiry is negative in its expiry month. */
  reseller_rebates_sen: number;
  /** ADR-139 decision 22: rebate credit forfeited at closure, added to operating profit. */
  reseller_rebate_breakage_sen: number;
  /** Always the CURRENT balance, never scoped to the viewed period — see MonthlyAccountingSummaryService::resellerWalletBalance()'s doc comment. */
  reseller_wallet_balance_sen: number;
  /** Information only: already taken out of their envelopes, never subtracted from operating profit. */
  envelope_manual_expenses_sen: number;
  /** ADR-153 decision 9: marketing voucher charges less returns this month; information only. */
  marketing_vouchers_envelope_sen: number;
  /** ADR-118 V12/V13: journal lines only, never in operating profit (the payment already left its envelope). */
  kol_fees_accrued_sen: number;
  kol_fees_paid_sen: number;
  /** Positive: prepaid (an asset). Negative: owed to KOLs (accrued expense). */
  kol_prepaid_balance_sen: number;
  /**
   * ADR-148 S17, S20: PekanClip, a marketing cost like KOL fees and never in operating profit.
   * Accrued = clip credits net of reversals this month; paid = payouts sent; payable = owed to
   * clippers at month end (negative: owed by them after a clawback). Absent on a month closed before PR 6.
   */
  clip_fees_accrued_sen: number;
  clip_fees_paid_sen: number;
  clip_fees_payable_sen: number;
  /** ADR-083 2026-10-10 addendum, decision 11 — what the month close allocates. */
  operating_profit_sen: number;
}

/** ADR-083 2026-10-10 addendum, decision 13 — every figure except the cash accounts the founder types in. */
export interface CashPosition {
  /** supplier_prepaid_sen plus one `{gateway}_unsettled_net_sen` per gateway (ADR-022 2026-12-04 addendum, decision 24). */
  assets: Record<string, number>;
  claims: {
    envelopes_sen: number;
    reseller_wallets_sen: number;
    affiliate_earnings_sen: number;
    affiliate_withdrawals_unpaid_sen: number;
    vouchers_outstanding_sen: number;
    orders_undelivered_sen: number;
    /** ADR-125 decision 20: owed to pay-after suppliers. Absent on a month closed before it existed. */
    supplier_payable_sen?: number;
    /** ADR-139 decision 21: rebate earned, neither claimed nor lapsed. Absent on a month closed before it existed. */
    reseller_rebates_payable_sen?: number;
  };
  /** What the envelopes should hold, from posting headers; differs from claims.envelopes_sen only if a posting is booked wrongly. */
  envelope_identity_sen: number;
  chip_unsettled_count: number;
  /** Payments not settled yet, per gateway. Absent on a month closed before it existed. */
  unsettled_counts?: Record<string, number>;
  /** Present on a closed month's snapshot. */
  cash_accounts_sen?: number;
  gap_sen?: number;
}

export interface CashBalance {
  cash_account_id: number;
  name: string;
  balance_sen: number;
  /** The bank statement's other figures; absent on a month closed before ADR-083's 2026-12-29 second addendum. */
  opening_sen?: number;
  in_sen?: number;
  out_sen?: number;
}

/** An active cash account as the close asks for it. */
export interface CloseCashAccount {
  id: number;
  name: string;
  /** What it held at the last close; null when that close did not have it. */
  last_balance_sen: number | null;
  /** The evidence id of this account's statement for the month. */
  statement_id: number;
  has_statement_file: boolean;
}

/** ADR-083 2026-10-10 addendum, decisions 9–14 — one month's close, or its preview. */
export type SummarySection = "profit" | "moved" | "envelopes" | "balances";
export type SummaryLineKey = Exclude<keyof MonthlyAccountingSummary, "operating_profit_sen" | "cogs_fallback_order_count">;

export interface MonthClose {
  period: string;
  label: string;
  /** Why this month can't be closed now; null when it can, or when it is closed. */
  blocked_reason: string | null;
  /** The month's journal lines (ADR-083 2026-11-25 Monthly Summary speed addendum, decision 2). */
  lines: MonthlyAccountingSummary;
  /** ADR-083 2026-12-07 addendum, decision 5: each line's section, in display order; the backend's one list. */
  line_sections: Record<SummarySection, SummaryLineKey[]>;
  /** What operating profit adds (+1) or subtracts (−1): the same list operatingProfit() sums. */
  profit_terms: Partial<Record<SummaryLineKey, 1 | -1>>;
  /** A line drawn under the profit term it explains, with no sign of its own. */
  detail_of: Partial<Record<SummaryLineKey, SummaryLineKey>>;
  /** Sales plus membership revenue (decision 10). */
  revenue_sen: number;
  /** Decision 9: e.g. a marketing voucher the expiry sweep could not return; the page still loads. */
  warnings: string[];
  operating_profit_sen: number;
  prior_adjustment_sen: number;
  /** When the earlier closed months' figures were last checked (nightly); null when computed for this view. The close recomputes them. */
  prior_checked_at: string | null;
  allocate_sen: number;
  envelope_expenses: { category: string; label: string; amount_sen: number }[];
  /** ADR-118 V13: KOL fees in their month of service (KOL payments are not in envelope_expenses). */
  kol_fees_accrued_sen: number;
  /** ADR-148 S17: PekanClip clip fees in their month (credits net of reversals). */
  clip_fees_accrued_sen: number;
  /** Envelope expenses, marketing vouchers net of returns, KOL and clip fees accrued: the one total `net_sen` subtracts. */
  expenses_after_profit_sen: number;
  net_sen: number;
  /** The gap the previous close carries. Only the change from it reaches the profit and loss (ADR-083 2026-12-29 addendum, decision 2). */
  previous_gap_sen: number;
  position: CashPosition;
  /** Marks the figures on this page; sent back with the close. Null once closed. */
  figures_key: string | null;
  /** Why the last try to close this month failed, also when nobody was watching. */
  last_close_error: string | null;
  /** The label of each key in position.assets, from the backend. */
  asset_labels: Record<string, string>;
  close: {
    id: number;
    operating_profit_sen: number;
    drift_sen: number;
    cash_balances: CashBalance[];
    gap_sen: number;
    gap_note: string | null;
    closed_by: string | null;
    closed_at: string;
    can_reopen: boolean;
    /** ADR-083 2026-11-25 addendum: the latest version of the accountant's pack, or null before the first build is queued. */
    pack: MonthEndPack | null;
  } | null;
  envelopes: { id: number; name: string }[];
  cash_accounts: CloseCashAccount[];
  /** ADR-083 2026-11-25 addendum, decision 5: records that moved real money with no proof; the month can't close while any is listed. */
  proof_gaps: ProofGap[];
  /** ADR-022 2026-12-10 addendum, decision 4a: payouts created by the month end and not recorded yet; the close waits for them. */
  payouts_to_record: PayoutToRecord[];
}

export interface PayoutToRecord {
  id: number;
  gateway: string;
  amount_sen: number | null;
  status: string;
  arrival_date: string | null;
  /** In the month-end window: Confirm bank date on the Payment Settlements page. */
  needs_bank_date: boolean;
  unrecordable_reason: string | null;
  label: string;
}

export type EvidenceSubjectType = "envelope_posting" | "supplier_transfer" | "wallet_manual_credit" | "wallet_closure_refund" | "voucher_cash_refund" | "withdrawal" | "bank_statement";

export interface ProofGap {
  subject_type: EvidenceSubjectType;
  subject_label: string;
  subject_id: number;
  /** Malaysia day of the money movement. */
  date: string;
  /** 0 for a bank statement of an open month: its balance is typed at the close. */
  amount_sen: number;
  description: string;
  /** `file_missing`: a proof is recorded but its file is not in storage. */
  problem: "no_proof" | "file_missing";
}

/** ADR-083 2026-11-25 addendum, decision 6: a proof file or a written reason, allowed on a closed month too. */
export function addAccountingEvidence(subjectType: EvidenceSubjectType, subjectId: number, proof: { file: File } | { note: string }) {
  const formData = new FormData();
  formData.append("subject_type", subjectType);
  formData.append("subject_id", String(subjectId));
  if ("file" in proof) formData.append("file", proof.file);
  else formData.append("note", proof.note);
  return apiUpload<{ evidence: { id: number } }>("/api/accounting/evidence", formData);
}

export interface CloseMonthValues {
  year: number;
  month: number;
  lines: { budget_envelope_id: number; amount_sen: number }[];
  cash_balances: { cash_account_id: number; opening_sen: number; in_sen: number; out_sen: number; balance_sen: number }[];
  gap_note: string | null;
  /** From the MonthClose on screen: the backend refuses a close when its figures have changed since. */
  figures_key: string;
}

export async function getMonthClose(year: number, month: number, wait?: WaitOptions): Promise<MonthClose> {
  const path = `/api/accounting/month-close?year=${year}&month=${month}`;
  try {
    const answer = await fetchOrWait<MonthClose | { close: { id: number } }>(path, {}, wait);
    if ("period" in answer) return answer;
  } catch (err) {
    // The close under way failed: the month itself says why (`last_close_error`).
    if (!(err instanceof ApiError && err.payload?.kind === "close")) throw err;
  }
  // What was under way was the month's own close, and it has ended: now read the month.
  return fetchOrWait<MonthClose>(path, {}, wait);
}

export function closeMonth(values: CloseMonthValues, wait?: WaitOptions) {
  return fetchOrWait<{ close: { id: number } }>("/api/accounting/month-close", { method: "POST", body: values }, wait);
}

export function reopenMonthClose(closeId: number, reason: string) {
  return apiFetch<{ close: { id: number } }>(`/api/accounting/month-close/${closeId}/reopen`, { method: "POST", body: { reason } });
}

export function createCashAccount(name: string) {
  return apiFetch<{ cash_account: { id: number } }>("/api/accounting/cash-accounts", { method: "POST", body: { name } });
}

export function updateCashAccount(id: number, values: { name?: string; is_active?: boolean }) {
  return apiFetch<{ cash_account: { id: number } }>(`/api/accounting/cash-accounts/${id}`, { method: "PATCH", body: values });
}

export interface MonthEndPack {
  id: number;
  version: number;
  status: "pending" | "ready" | "failed";
  /** Why this version was made: the close, late proof, or a rebuild. */
  reason: string;
  error: string | null;
  built_at: string | null;
  size_bytes: number | null;
}

export function downloadMonthEndPack(pack: Pick<MonthEndPack, "id" | "version">, period: string) {
  return apiDownload(`/api/accounting/month-end-packs/${pack.id}/download`, `month-end-pack-${period}-v${pack.version}.zip`);
}

export function rebuildMonthEndPack(closeId: number) {
  return apiFetch<{ pack: MonthEndPack }>(`/api/accounting/month-close/${closeId}/pack`, { method: "POST" });
}


/** ADR-083 2026-12-07 addendum — the Accounting Overview, one month at a time. Every figure is the backend's. */
export interface AccountingOverview {
  period: string;
  label: string;
  is_closed: boolean;
  /** The running month only: how far into it we are (decision 6). */
  days_elapsed: number | null;
  days_in_month: number;
  revenue_sen: number | null;
  operating_profit_sen: number | null;
  /** Operating profit less what the envelopes bore: the Monthly Summary's "After envelope spending". */
  net_sen: number;
  /** The closed month before, only when this month is closed too (decision 6). */
  previous: OverviewTrendMonth | null;
  trend: OverviewTrendMonth[];
  /** As of the latest close up to this month (decision 7); null before the first close. */
  position: {
    period: string;
    label: string;
    holds: { key: string; label: string; amount_sen: number }[];
    owes: { key: string; label: string; amount_sen: number }[];
    holds_sen: number;
    owes_sen: number;
    gap_sen: number;
    gap_note: string | null;
  } | null;
  close: { closed_at: string; closed_by: string | null; pack: MonthEndPack | null } | null;
  blocked_reason: string | null;
  proof_gap_count: number;
  warnings: string[];
  envelopes: { id: number; name: string; balance_sen: number; month_change_sen: number }[];
  loan_balances: { counterparty: string; label: string; balance_sen: number }[];
  settlements: Record<string, { name: string; matched: number; variance: number; unrecorded_payouts: number; latest_to: string | null }>;
}

export interface OverviewTrendMonth {
  period: string;
  label: string;
  closed: boolean;
  revenue_sen: number | null;
  operating_profit_sen: number | null;
}

export function getAccountingOverview(year: number, month: number, wait?: WaitOptions) {
  return fetchOrWait<AccountingOverview>(`/api/accounting/overview?year=${year}&month=${month}`, {}, wait);
}
