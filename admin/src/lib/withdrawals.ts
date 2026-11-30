import { apiDownload, apiFetch, apiUpload } from "@/lib/api-client";

export type WithdrawalStatus = "pending" | "approved" | "rejected" | "completed";

export interface Withdrawal {
  id: number;
  owner_type: "platform" | "affiliate";
  /** ADR-132: who the ticket is for; null on a platform withdrawal. */
  affiliate: { id: number; name: string | null } | null;
  /** ADR-132: `YYYY-MM` of the monthly payout that opened it; null on a manual-era ticket. */
  payout_period: string | null;
  amount: number;
  bank_name: string;
  bank_account_no: string;
  bank_account_holder: string;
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
  skipped: { affiliate_id: number; name: string; balance: number; reserve: number; amount: number; skip: PayoutSkip }[];
  stale_tickets: { id: number; affiliate_id: number; name: string | null; amount: number; payout_period: string }[];
}

export function getPayoutRun() {
  return apiFetch<PayoutRunResponse>("/api/withdrawals/payout-run");
}

export function listWithdrawals() {
  return apiFetch<WithdrawalIndexResponse>("/api/withdrawals");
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
}

/** Record a payout transfer already sent, with its proof (ADR-083 2026-11-25 addendum, decision 7). */
export function completeWithdrawal(id: number, values: CompleteWithdrawalValues) {
  const formData = new FormData();
  Object.entries(values).forEach(([key, value]) => formData.append(key, value));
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
