import { apiFetch } from "@/lib/api-client";

/**
 * SET-7/SET-11 — see backend/app/Http/Controllers/Middleware/PaymentMethodController.php
 * and the create_payment_methods_table migration's doc comment for
 * the full "why admin-curated, why /middleware" reasoning. `gateway`
 * is schema readiness for a future second payment gateway (2026-07-25
 * multi-gateway seam) — only 'chip' is real today (ADR-022 2026-09-01).
 */
export interface PaymentMethod {
  id: number;
  channel_code: string;
  label: string;
  category: string;
  gateway: string;
  is_active: boolean;
  percentage_rate: string; // decimal cast serializes as a string
  flat_fee_sen: number;
  requires_issuer: boolean;
  last_tested_at: string | null;
  last_test_result: string | null;
  // ADR-022 2026-12-04 addendum, decision 14: where the method is offered.
  offered_storefront: boolean;
  offered_membership: boolean;
  offered_reseller_topup: boolean;
}

export type PaymentSurfaceField = "offered_storefront" | "offered_membership" | "offered_reseller_topup";

export const PAYMENT_SURFACES: { field: PaymentSurfaceField; label: string }[] = [
  { field: "offered_storefront", label: "Storefront" },
  { field: "offered_membership", label: "Membership" },
  { field: "offered_reseller_topup", label: "Reseller top-up" },
];

/**
 * ADR-104 R19 — the one display label for an order's stored
 * `payment_method` (the checkout category, `wallet` for a reseller-wallet
 * order, `voucher` when a voucher covered the whole price). Reports and
 * Order Detail both read it; anything unmapped falls back to Title Case.
 */
const PAYMENT_METHOD_LABELS: Record<string, string> = {
  fpx: "FPX",
  duitnow_qr: "DuitNow QR",
  card: "Card",
  ewallet: "E-wallet",
  wallet: "Wallet",
  voucher: "Voucher (full cover)",
};

/**
 * The method that took the payment, by its Middleware label ("GrabPay", not
 * just "E-wallet"), when the backend names one (`payment_channel_label` /
 * `channel_label`, PaymentMethod::paidThroughLabel()); otherwise the category.
 */
export function paidThroughLabel(method: string | null | undefined, channelLabel: string | null | undefined): string {
  return channelLabel ?? paymentMethodLabel(method);
}

export function paymentMethodLabel(method: string | null | undefined): string {
  if (!method) return "—";
  return (
    PAYMENT_METHOD_LABELS[method] ??
    method
      .split("_")
      .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
      .join(" ")
  );
}

export function listPaymentMethods(params: { category?: string } = {}) {
  const query = new URLSearchParams();
  if (params.category) query.set("category", params.category);
  const qs = query.toString();

  return apiFetch<PaymentMethod[]>(`/api/middleware/payment-methods${qs ? `?${qs}` : ""}`);
}

export function updatePaymentMethodStatus(id: number, isActive: boolean) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/status`, {
    method: "PATCH",
    body: { is_active: isActive },
  });
}

export function updatePaymentMethodFee(id: number, percentageRate: number, flatFeeSen: number) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/fee`, {
    method: "PATCH",
    body: { percentage_rate: percentageRate, flat_fee_sen: flatFeeSen },
  });
}

export function updatePaymentMethodSurfaces(id: number, surfaces: Record<PaymentSurfaceField, boolean>) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/surfaces`, {
    method: "PATCH",
    body: surfaces,
  });
}

export function testPaymentMethod(id: number) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/test`, {
    method: "POST",
  });
}
