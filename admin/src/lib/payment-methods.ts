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
  flat_fee_minor: number;
  /** Decision 6: the least fee base (after discounts, before the fee) this method takes; 0 = none. */
  min_order_minor: number;
  /** ADR-154 2026-12-14 addendum, decision 4: the row's charge currency; every *_minor amount is in it. */
  currency: string;
  min_fee_minor: number;
  max_order_minor: number | null;
  fee_bands: { from_minor: number; percentage_rate: number; flat_fee_minor: number }[] | null;
  requires_issuer: boolean;
  last_tested_at: string | null;
  last_test_result: string | null;
  // ADR-022 2026-12-04 addendum, decision 14: where the method is offered.
  offered_storefront: boolean;
  offered_membership: boolean;
  offered_reseller_topup: boolean;
  /** ADR-022 2026-12-14 second addendum, decision 1: how long a payment on this method may be paid. */
  payable_minutes: number;
  /** How long its QR lives when we show it ourselves; null = not shown as our QR (storefront only, decision 9). */
  qr_lifetime_seconds: number | null;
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

export function updatePaymentMethodFee(id: number, percentageRate: number, flatFeeMinor: number, minOrderMinor: number) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/fee`, {
    method: "PATCH",
    body: { percentage_rate: percentageRate, flat_fee_minor: flatFeeMinor, min_order_minor: minOrderMinor },
  });
}

export function updatePaymentMethodWindow(id: number, payableMinutes: number, qrLifetimeSeconds: number | null) {
  return apiFetch<PaymentMethod>(`/api/middleware/payment-methods/${id}/window`, {
    method: "PATCH",
    body: { payable_minutes: payableMinutes, qr_lifetime_seconds: qrLifetimeSeconds },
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

/** A real RM1 payment for the channel: where the customer would land, to look at without paying. */
export function previewPaymentMethod(id: number) {
  return apiFetch<{ url: string }>(`/api/middleware/payment-methods/${id}/preview`, {
    method: "POST",
  });
}

/** A row's amount in its own currency: "RM1.00", "SGD 0.20". */
export function formatMethodMinor(minor: number, currency: string): string {
  return `${currency === "MYR" ? "RM" : `${currency} `}${(minor / 100).toFixed(2)}`;
}

/** The parts of a fee that only some rows have (minimum fee, ceiling, bands), for display; empty when none. */
export function feeLimitsSummary(method: PaymentMethod): string {
  const money = (minor: number) => formatMethodMinor(minor, method.currency);
  return [
    method.min_fee_minor > 0 ? `min fee ${money(method.min_fee_minor)}` : null,
    method.max_order_minor !== null ? `max ${money(method.max_order_minor)}` : null,
    ...(method.fee_bands ?? []).map((b) => `from ${money(b.from_minor)}: ${b.percentage_rate}% + ${b.flat_fee_minor}¢`),
  ]
    .filter(Boolean)
    .join(" · ");
}
