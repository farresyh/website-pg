import { apiFetch, apiUpload, apiDownload } from "@/lib/api-client";
import type { FeeTerms } from "@/lib/campaigns";


/**
 * ADR-083 Envelope Ledger, reshaped by the 2026-10-10 addendum: every action
 * is one posting (a header) with signed lines into or out of envelopes. An
 * envelope is an allocation ("what this money is for"), never a location —
 * supplier top-ups and CHIP payouts never appear here. All amounts are MYR sen.
 */
export interface BudgetEnvelope {
  id: number;
  name: string;
  /** Archived envelopes are hidden from the active grid; their history stays. Archiving needs a zero balance. */
  is_active: boolean;
  balance_sen: number;
}

export interface Option {
  value: string;
  label: string;
}

export type PostingType = "funding" | "transfer" | "expense" | "director_paid_expense" | "repayment" | "distribution";

export interface LoanBalance {
  counterparty: string;
  label: string;
  balance_sen: number;
}

export interface BudgetEnvelopeIndex {
  envelopes: BudgetEnvelope[];
  posting_types: Option[];
  directors: Option[];
  fund_types: Option[];
  expense_categories: Option[];
  /** What the company owes each director, computed from postings. */
  loan_balances: LoanBalance[];
  /** ADR-118 V12: KOL campaigns an Advertising payment can be tagged to. */
  campaigns: CampaignOption[];
}

export interface CampaignOption {
  id: number;
  name: string;
  /** ADR-118 V31: this month's terms (not an amount); null when no fee row covers it. */
  terms: FeeTerms | null;
  /** Positive: paid ahead (prepaid). Negative: owed to the KOL (accrued). */
  balance_sen: number;
}

/** ADR-118 V12: what a payment would leave, before it is saved. */
export interface CampaignPaymentPreview {
  balance_before_sen: number;
  balance_after_sen: number;
  /** `YYYY-MM`, the last month the balance covers; null while the KOL is still owed. */
  covers_until: string | null;
}

export function previewCampaignPayment(campaignId: number, amountSen: number, date: string) {
  return apiFetch<CampaignPaymentPreview>(`/api/accounting/campaigns/${campaignId}/payment-preview?amount_sen=${amountSen}&date=${date}`);
}

/** One line in one envelope, with its posting's details. */
export interface BudgetEnvelopeEntry {
  id: number;
  posting_id: number;
  type: string;
  type_label: string;
  /** This line's signed amount — positive into the envelope, negative out. */
  amount_sen: number;
  posting_amount_sen: number;
  transaction_date: string;
  description: string;
  counterparty: string | null;
  counterparty_label: string | null;
  fund_type_label: string | null;
  expense_category_label: string | null;
  /** ADR-118 V12: the KOL campaign a fee payment belongs to. */
  campaign_name: string | null;
  reference_no: string | null;
  /** Why it was recorded although it looks like an earlier posting. */
  duplicate_reason: string | null;
  has_receipt: boolean;
  reverses_posting_id: number | null;
  is_voided: boolean;
  created_by: string | null;
  created_at: string;
}

export interface PostingLine {
  budget_envelope_id: number;
  /** Signed sen. */
  amount_sen: number;
}

export interface RecordPostingValues {
  type: PostingType;
  transaction_date: string;
  description: string;
  lines: PostingLine[];
  counterparty?: string;
  fund_type?: string;
  expense_category?: string;
  campaign_id?: number;
  reference_no?: string;
  receipt?: File | null;
  /** One per form: sending the same form twice records once. */
  idempotency_key: string;
  duplicate_reason?: string;
}

export function getBudgetEnvelopes() {
  return apiFetch<BudgetEnvelopeIndex>("/api/accounting/envelopes");
}

export function createBudgetEnvelope(name: string) {
  return apiFetch<{ envelope: BudgetEnvelope }>("/api/accounting/envelopes", { method: "POST", body: { name } });
}

/** Rename and/or archive/reactivate — never a hard delete. */
export function updateBudgetEnvelope(envelopeId: number, values: { name?: string; is_active?: boolean }) {
  return apiFetch<{ envelope: BudgetEnvelope }>(`/api/accounting/envelopes/${envelopeId}`, { method: "PATCH", body: values });
}

export function getBudgetEnvelopeEntries(envelopeId: number, filters: { from?: string; to?: string } = {}) {
  const params = new URLSearchParams();
  if (filters.from) params.set("from", filters.from);
  if (filters.to) params.set("to", filters.to);
  const qs = params.toString();

  return apiFetch<{ entries: BudgetEnvelopeEntry[] }>(`/api/accounting/envelopes/${envelopeId}/entries${qs ? `?${qs}` : ""}`);
}

/** The backend enforces every type's rules (signs, sums, required fields) and answers 422 with the reason. */
export function recordPosting(values: RecordPostingValues) {
  const formData = new FormData();
  formData.append("type", values.type);
  formData.append("transaction_date", values.transaction_date);
  formData.append("description", values.description);
  values.lines.forEach((line, i) => {
    formData.append(`lines[${i}][budget_envelope_id]`, String(line.budget_envelope_id));
    formData.append(`lines[${i}][amount_sen]`, String(line.amount_sen));
  });
  if (values.counterparty) formData.append("counterparty", values.counterparty);
  if (values.fund_type) formData.append("fund_type", values.fund_type);
  if (values.expense_category) formData.append("expense_category", values.expense_category);
  if (values.campaign_id) formData.append("campaign_id", String(values.campaign_id));
  if (values.reference_no) formData.append("reference_no", values.reference_no);
  if (values.receipt) formData.append("receipt", values.receipt);
  formData.append("idempotency_key", values.idempotency_key);
  if (values.duplicate_reason) formData.append("duplicate_reason", values.duplicate_reason);

  return apiUpload<{ posting: { id: number } }>("/api/accounting/envelope-postings", formData);
}

/** Reverses every line of the posting; the original stays. A posting is voided at most once. */
export function voidPosting(postingId: number, reason: string) {
  return apiFetch<{ reversal: { id: number } }>(`/api/accounting/envelope-postings/${postingId}/void`, { method: "POST", body: { reason } });
}

/** Auth-gated (private disk) — Blob + object-URL download. */
export async function downloadPostingReceipt(postingId: number): Promise<void> {
  await apiDownload(`/api/accounting/envelope-postings/${postingId}/receipt`, `envelope-posting-${postingId}-receipt`);
}

export async function downloadEnvelopeExport(): Promise<void> {
  await apiDownload("/api/accounting/envelopes/export", "envelope-ledger.csv");
}

/** "12.34" → 1234; NaN for anything that isn't a plain amount. */
export function rmToSen(rm: string): number {
  return /^\d+(\.\d{1,2})?$/.test(rm.trim()) ? Math.round(parseFloat(rm) * 100) : NaN;
}
