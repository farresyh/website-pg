import { z } from "zod";
import { apiFetch, apiFetchText } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";

/**
 * Real contract for GET /api/track-order/{orderNumber}
 * (TrackOrderController) — deliberately narrow, customer-safe fields
 * only, see the controller's own doc comment for what's excluded.
 *
 * ADR-044: schema is the source of truth for the response shape below.
 * ADR-047: also the contract for `OrderStatusUpdated`'s broadcast payload
 * (backend/app/Events/OrderStatusUpdated.php) — same narrow shape, one
 * source of truth for both the poll and the push path rather than two
 * schemas that could silently drift apart.
 */
/** ADR-154 2026-12-14 4c addendum: an amount as the API gives it (`Money` in lib/money). */
export const MoneySchema = z.object({ minor: z.number(), currency: z.string(), display: z.string() });

export const TrackedOrderSchema = z.object({
  order_number: z.string(),
  // ADR-154 2026-12-16 PR 7b addendum, point 4: the status page has no prefix,
  // so its links take the order's region. Optional so an older push parses (Malaysia).
  region: z.string().optional(),
  game: z.object({ name: z.string(), slug: z.string() }).nullable(),
  // ADR-022 2026-12-14 second addendum, decision 10: Try Again picks it again.
  package_id: z.number().nullable().optional(),
  package_name: z.string().nullable(),
  // ADR-125 decisions 31/38: a login order's identifier arrives masked.
  player_id: z.string(),
  server_id: z.string().nullable(),
  // ADR-125: "login" orders word their copy by kind; optional so a push
  // from an older backend still parses.
  fulfilment_kind: z.enum(["uid", "login"]).optional(),
  player_label: z.string().nullable().optional(),
  login_wipe_hours: z.number().nullable().optional(),
  // ADR-065 — masked server-side; the raw contact values never reach
  // this endpoint (see TrackOrderController's doc comment).
  customer_name_masked: z.string().nullable(),
  customer_email_masked: z.string().nullable(),
  customer_phone_masked: z.string().nullable(),
  // ADR-065 — customer-facing payment breakdown, all integer sen.
  payment_method: z.string().nullable(),
  // ADR-022 2026-12-11 PayLater addendum, decision 10: the method's name, as the receipt says it.
  payment_method_label: z.string().nullable().optional(),
  // ADR-154 2026-12-14 4c addendum: each amount in the currency paid, ready
  // to show; the old ringgit keys are no longer read (item 226).
  // ADR-118 V18: `selling_price` is after the KOL promo.
  selling_price_money: MoneySchema,
  voucher_discount_money: MoneySchema,
  promo_discount_money: MoneySchema,
  transaction_fee_money: MoneySchema,
  final_amount_money: MoneySchema,
  // ADR-022 2026-12-14 second addendum, decisions 6–8: the page watches a
  // Pending order until its window ends, and shows our own QR. `payload` is
  // null once the QR has ended while the order is still Pending.
  payment_expires_at: z.string().nullable().optional(),
  payment_qr: z
    .object({ payload: z.string().nullable(), method: z.string().nullable(), amount: MoneySchema, expires_at: z.string() })
    .nullable()
    .optional(),
  payment_status: z.enum(["pending", "paid", "failed"]),
  // "needs_review" (ADR-026) was missing here — a real, pre-existing gap
  // this ADR-047 build found while reusing this schema for the broadcast
  // payload: any order reaching that state would have failed to parse on
  // both the poll and (without this fix) the new push path alike.
  // ADR-094 decision 28: "partially_delivered" — final; an unknown value
  // here would drop the realtime push and leave the page polling forever.
  delivery_status: z.enum(["not_started", "processing", "delivered", "failed", "pending", "needs_review", "partially_delivered"]),
  // ADR-147 decision 14: set (UTC) while a paid order waits for its
  // supplier's scheduled cutoff to end. Optional so an older backend parses.
  held_until: z.string().nullable().optional(),
  created_at: z.string(),
  // ADR-053 decisions 3/4 — drives the review popup: shown once
  // delivered and this is still false, never re-shown once a review
  // exists. Server-truth, no client-side dismiss-forever state.
  has_review: z.boolean(),
  // ADR-126 decision 10: a joki order's climb and latest rank (labels
  // only). Optional so a push from an older backend still parses.
  joki: z
    .object({
      from: z.string().nullable(),
      to: z.string().nullable(),
      current: z.string().nullable(),
      current_at: z.string().nullable(),
      is_express: z.boolean(),
    })
    .nullable()
    .optional(),
  // ADR-055 2026-12-08 addendum (item 150): savings only, never cost or
  // margin. Optional so a push from an older backend still parses.
  buyer_promo: z
    .object({
      membership: z
        .object({
          plan_name: z.string(),
          // ADR-154 PR 7b addendum, point 17: in the order's currency.
          fee_from_money: MoneySchema,
          member_price_money: MoneySchema.nullable(),
          saving_money: MoneySchema.nullable(),
          typical_saving_percent: z.number().nullable(),
        })
        .nullable(),
      night_market: z.object({ open: z.boolean(), opens_at: z.string().nullable() }).nullable(),
    })
    .nullable()
    .optional(),
});

export type BuyerPromo = NonNullable<z.infer<typeof TrackedOrderSchema>["buyer_promo"]>;

export type TrackedOrder = z.infer<typeof TrackedOrderSchema>;

export async function trackOrder(orderNumber: string) {
  const path = `/api/track-order/${encodeURIComponent(orderNumber)}`;
  const raw = await apiFetch<unknown>(path);
  return parseResponse(TrackedOrderSchema, raw, "TrackedOrder", path);
}

/**
 * ADR-110 2026-10-29 addendum: asks the backend to check an unpaid order with
 * CHIP once, so a payment the customer cancelled at the bank shows as failed
 * now (not at the next sweep). Returns the order exactly like `trackOrder`.
 */
export async function checkOrderPayment(orderNumber: string) {
  const path = `/api/track-order/${encodeURIComponent(orderNumber)}/check-payment`;
  const raw = await apiFetch<unknown>(path, { method: "POST" });
  return parseResponse(TrackedOrderSchema, raw, "TrackedOrder", path);
}

/** Our own QR as an SVG (brand-scoped; 404 once the QR has ended). */
export function paymentQrSvg(orderNumber: string): Promise<string> {
  return apiFetchText(`/api/track-order/${encodeURIComponent(orderNumber)}/qr.svg`);
}
