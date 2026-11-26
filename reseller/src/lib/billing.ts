import type { BadgeTone } from "@/components/composites";

/**
 * ADR-131 2026-11-26 addendum: one row of the Billing tab, as
 * `GET /api/reseller-portal/wallet/billing` returns it. Money comes from the
 * server (fee and total are null when nothing was charged); the portal only
 * words the status.
 */
export interface BillingPayment {
  kind: "attempt" | "manual";
  receipt_number: string | null;
  date: string;
  amount_sen: number;
  fee_sen: number | null;
  total_sen: number | null;
  method: string;
  status: "paid" | "pending" | "failed" | "expired";
  end_cause: string | null;
  expires_at: string | null;
}

/** ADR-135 2026-11-26 addendum: why an attempt ended, as the reseller reads it. */
const END_CAUSE: Record<string, string> = {
  portal_cancel: "Cancelled by you",
  bot_cancel: "Cancelled by you",
  bank_failed: "Declined by bank",
  expired: "Expired after 30 minutes",
  checkout_failed: "Payment page could not open",
};

export interface BillingStatus {
  label: string;
  tone: BadgeTone;
  /** The reason under the badge; null for paid and pending rows. */
  detail: string | null;
  charged: boolean;
}

export function billingStatus(row: Pick<BillingPayment, "status" | "end_cause">): BillingStatus {
  if (row.status === "paid") return { label: "Paid", tone: "success", detail: null, charged: true };
  if (row.status === "pending") return { label: "Awaiting payment", tone: "warning", detail: null, charged: false };

  // An attempt that ended before the cause was stored shows its status alone.
  const fallback = row.status === "expired" ? "Expired" : "Failed";
  return { label: "Not charged", tone: "neutral", detail: (row.end_cause && END_CAUSE[row.end_cause]) || fallback, charged: false };
}
