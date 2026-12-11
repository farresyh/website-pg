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
  /** The category's name, from the backend (ADR-022 2026-12-11 PayLater addendum, decision 10). */
  category_label: string;
  gateway: string;
  is_active: boolean;
  percentage_rate: string; // decimal cast serializes as a string
  flat_fee_sen: number;
  /** Decision 6: the least fee base (after discounts, before the fee) this method takes; 0 = none. */
  min_order_sen: number;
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
 * The method that took an order's payment ("GrabPay", not just "e-wallet"),
 * or, when no method row names it, the stored value's name ("Voucher (full
 * cover)", "Wallet", a category's name): the backend names both
 * (`payment_channel_label` / `channel_label`, PaymentMethod::paidThroughLabel()
 * and orderMethodLabel(), ADR-022 2026-12-11 PayLater addendum, decision 10),
 * so no label map lives here.
 */
export function paidThroughLabel(method: string | null | undefined, channelLabel: string | null | undefined): string {
  return channelLabel ?? method ?? "—";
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

export function updatePaymentMethodFee(id: number, percentageRate: number, flatFeeSen: number, minOrderSen: number) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/fee`, {
    method: "PATCH",
    body: { percentage_rate: percentageRate, flat_fee_sen: flatFeeSen, min_order_sen: minOrderSen },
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
