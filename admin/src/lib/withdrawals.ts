import { apiDownload, apiFetch, apiUpload } from "@/lib/api-client";

export type WithdrawalStatus = "pending" | "approved" | "rejected" | "completed";

export interface Withdrawal {
  id: number;
  owner_type: WithdrawalOwnerType;
  /** ADR-148 T18: who the ticket is for (an affiliate on Withdrawals, a clipper on PekanClip → Payouts). */
  owner: { type: WithdrawalOwnerType; id: number; name: string | null };
  /** ADR-132: `YYYY-MM` of the monthly payout that opened it; null on a manual-era ticket. */
  payout_period: string | null;
  amount: number;
  bank_name: string;
  bank_account_no: string;
  bank_account_holder: string;
  /** ADR-148 W2–W4 (clipper tickets): the legal name, the bank's country, SWIFT and the TT fee the clipper bears. */
  payee_legal_name: string | null;
  bank_country: string | null;
  swift_bic: string | null;
  transfer_fee_sen: number;
  /** Gross − TT fee: what actually reaches the payee. */
  sent_sen: number;
  /** Clipper tickets only, else null: their first payout; the holder name differs from the legal name (W4). */
  first_payout: boolean | null;
  name_mismatch: boolean | null;
  status: WithdrawalStatus;
  admin_note: string | null;
  requested_by: number | null;
  approved_by: number | null;
  processed_at: string | null;
  /** ADR-083 2026-11-25 addendum: the day the bank transfer was sent (KL date), set on completion. */
  transferred_on: string | null;
  bank_reference: string | null;
  proof_path: string | null;
  created_at: string;
  /**
   * ADR-059 addendum, 2026-09-26: true when this withdrawal's bank details
   * differ from the affiliate's last admin-approved/completed payout —
   * `null` for a platform withdrawal or an affiliate's first-ever one
   * (no prior approval to compare against).
   */
  bank_details_changed_since_last_approval: boolean | null;
}

export type WithdrawalOwnerType = "affiliate" | "clipper";

export interface WithdrawalStats {
  count: number;
  total: number;
}

export interface WithdrawalIndexResponse {
  stats: Record<WithdrawalStatus, WithdrawalStats>;
  withdrawals: Withdrawal[];
}

export type PayoutSkip = "no_bank" | "below_min" | "open_ticket";

/** ADR-132 decision 10: the admin worklist beyond the tickets themselves. */
export interface PayoutRunResponse {
  period: string;
  skipped: { affiliate_id: number; name: string; balance: number; reserve: number; held: number; amount: number; skip: PayoutSkip }[];
  stale_tickets: { id: number; affiliate_id: number; name: string | null; amount: number; payout_period: string }[];
}

export function getPayoutRun() {
  return apiFetch<PayoutRunResponse>("/api/withdrawals/payout-run");
}

export function listWithdrawals(ownerType: WithdrawalOwnerType = "affiliate") {
  return apiFetch<WithdrawalIndexResponse>(`/api/withdrawals?owner_type=${ownerType}`);
}

export function approveWithdrawal(id: number) {
  return apiFetch<Withdrawal>(`/api/withdrawals/${id}/approve`, { method: "PATCH" });
}

export function rejectWithdrawal(id: number) {
  return apiFetch<Withdrawal>(`/api/withdrawals/${id}/reject`, { method: "PATCH" });
}

export interface CompleteWithdrawalValues {
  transferred_on: string;
  bank_reference: string;
  proof: File;
  /** ADR-148 S16: the TT fee the bank actually charged on a clipper's foreign payout. */
  transfer_fee_sen?: number;
}

/** Record a payout transfer already sent, with its proof (ADR-083 2026-11-25 addendum, decision 7). */
export function completeWithdrawal(id: number, values: CompleteWithdrawalValues) {
  const formData = new FormData();
  Object.entries(values).forEach(([key, value]) => {
    if (value !== undefined) formData.append(key, typeof value === "number" ? String(value) : value);
  });
  return apiUpload<Withdrawal>(`/api/withdrawals/${id}/complete`, formData);
}

export function downloadWithdrawalProof(withdrawal: Pick<Withdrawal, "id">) {
  return apiDownload(`/api/withdrawals/${withdrawal.id}/proof`, `withdrawal-${withdrawal.id}-payout-proof`);
}

/** ADR-152 decision 7: the Commission Statement of the month a monthly ticket pays. */
export function downloadWithdrawalStatement(withdrawal: Pick<Withdrawal, "id">, format: "pdf" | "csv") {
  const name = format === "pdf" ? "commission-statement" : "commission-orders";
  return apiDownload(`/api/withdrawals/${withdrawal.id}/statement/${format}`, `${name}-ticket-${withdrawal.id}.${format}`);
}

/** ADR-148 decision 39: the TT fee on a Pending clipper ticket, audited server-side. */
export function updateTransferFee(id: number, transferFeeSen: number) {
  return apiFetch<Withdrawal>(`/api/withdrawals/${id}/transfer-fee`, { method: "PATCH", body: { transfer_fee_sen: transferFeeSen } });
}
