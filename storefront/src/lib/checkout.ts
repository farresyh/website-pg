import { isPossiblePhone } from "./phone";
import { z } from "zod";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";
import type { JokiSelection } from "@/lib/joki";

/**
 * Real request/response contracts for two backend endpoints —
 * POST /api/games/{game}/validate-player (PlayerValidationController)
 * and POST /api/checkout (CheckoutController). `gameId`/`packageId`
 * now come from the real public catalog (lib/catalog.ts), not
 * placeholder data.
 *
 * ADR-044: schemas are the source of truth for these shapes (`z.infer`
 * below), not separately hand-written interfaces — a schema and an
 * interface describing the same wire shape would just be two copies of
 * the same fact able to drift apart, which is what this ADR exists to
 * close.
 */

const JokiRankSchema = z.object({ tier_id: z.number(), division: z.number().nullable(), stars: z.number().nullable() });
const JokiSelectionSchema = z.object({
  from: JokiRankSchema.optional(),
  to: JokiRankSchema.optional(),
  is_express: z.boolean().optional(),
  hero_request: z.string().max(255).optional(),
  role: z.string().max(50).optional(),
  play_window: z.string().max(255).optional(),
});

const ValidatePlayerResultSchema = z.object({
  status: z.enum(["invalid", "region_unknown", "wrong_region", "wrong_zone", "valid"]),
  nickname: z.string().nullable(),
  country_code: z.string().nullable(),
  redirect_game: z.object({ slug: z.string(), name: z.string() }).nullable(),
  // ADR-005 2026-10-16 third addendum — a zone game's UID server; `zone` is
  // the zone this store sells for it, null when it sells none.
  server: z.string().nullable().optional(),
  zone: z.string().nullable().optional(),
});

export type ValidatePlayerResult = z.infer<typeof ValidatePlayerResultSchema>;
export type ValidatePlayerStatus = ValidatePlayerResult["status"];

export async function validatePlayer(gameId: number, playerId: string, serverId?: string) {
  const path = `/api/games/${gameId}/validate-player`;
  const raw = await apiFetch<unknown>(path, {
    method: "POST",
    body: { player_id: playerId, server_id: serverId || undefined },
  });
  return parseResponse(ValidatePlayerResultSchema, raw, "ValidatePlayerResult", path);
}

/**
 * User-entered contact fields only (ADR-044 decision 4) — request-side
 * validation, client-side UX only, never a security boundary. Mirrors
 * `CreateCheckoutRequest::rules()` exactly (email/max:255,
 * name/max:50, phone/max:32) so this never rejects input the backend
 * would have accepted, or vice versa.
 */
export const CheckoutContactSchema = z.object({
  customer_email: z.string().trim().min(1, "Enter your email address.").email("Enter a valid email address.").max(255),
  customer_name: z.string().trim().min(1, "Enter your full name.").max(50, "Name must be 50 characters or fewer."),
  customer_phone: z.string().trim().min(1, "Enter your phone number.").max(32, "Phone number must be 32 characters or fewer."),
  // ADR-116 2026-12-13 addendum: the country the number is read in.
  customer_phone_country: z.string().length(2),
}).refine((c) => isPossiblePhone({ number: c.customer_phone, country: c.customer_phone_country }), {
  message: "Enter a valid phone number for the country chosen.",
  path: ["customer_phone"],
});

export type CheckoutContact = z.infer<typeof CheckoutContactSchema>;

const CheckoutPayloadSchema = z.object({
  game_id: z.number(),
  package_id: z.number(),
  ...CheckoutContactSchema.shape,
  // ADR-125 decision 32: a login game sends `credentials` instead; the
  // server sets player_id from the identifier field.
  player_id: z.string().optional(),
  server_id: z.string().optional(),
  credentials: z.record(z.string(), z.string()).optional(),
  credential_consent: z.boolean().optional(),
  channel_code: z.string(),
  // ADR-130: the FPX bank picked on our page; the backend refuses it on any other channel.
  fpx_bank_code: z.string().optional(),
  channel_properties: z.record(z.string(), z.unknown()).optional(),
  /**
   * Generated once per checkout attempt (OrderForm.tsx, when the Review
   * Modal opens) and reused across a resubmit of that same attempt —
   * lets the backend collapse a double-click or client-timeout retry
   * into the original Order instead of creating (and paying for) a
   * second one. See CheckoutController's idempotency_key lookup.
   */
  idempotency_key: z.string(),
  /**
   * ADR-024: only the code itself, never a discount amount (ORD-9) —
   * CheckoutService resolves the real discount server-side from the
   * voucher's own stored remaining/ownership, the same way
   * lib/vouchers.ts's previewVoucher() already does for the Review
   * Modal's own "Apply" preview.
   */
  voucher_code: z.string().optional(),
  /** ADR-118: a KOL promo code; the server computes the discount, never the client. */
  promo_code: z.string().optional(),
  /** ADR-141: a Night Market card; the server prices it and refuses it with a promo code. */
  night_market_card_id: z.number().optional(),
  /** ADR-126: a joki order's climb and requests; the price is never sent (ORD-9). */
  joki: JokiSelectionSchema.optional(),
  /** ADR-151 decision 12: vendor cookie IDs and the page path, read by `trackingContext()`. Never money. */
  tracking: z.record(z.string(), z.string()).optional(),
});

export type CheckoutPayload = z.infer<typeof CheckoutPayloadSchema>;

const CheckoutResultSchema = z.object({
  order_number: z.string(),
  /** Sen, same convention as every money field on the backend (ORD-9) — never computed client-side. */
  final_amount: z.number(),
  payment_status: z.string(),
  /**
   * CHIP's checkout `actions` payload (normalised by ChipGateway), passed through
   * unchanged by CheckoutController — for a redirect-based channel
   * (FPX, confirmed live 2026-07-29) this is really an ARRAY of
   * `{type, descriptor, value}` objects, not a flat object. Left
   * unvalidated/`unknown` here — its real shape isn't confirmed
   * uniform across every channel/gateway yet; extractCheckoutRedirectUrl()
   * below does its own narrow, defensive parsing of it.
   */
  payment_actions: z.unknown(),
});

export type CheckoutResult = z.infer<typeof CheckoutResultSchema>;

/**
 * `membershipToken` (ADR-027 Phase 6): forwarded as `Authorization:
 * Bearer` (apiFetch's own `token` option) when the caller has one —
 * CheckoutController silently applies member pricing if it resolves to
 * a valid, quota-sufficient membership, and checks out at the standard
 * price exactly as a guest otherwise. Optional and best-effort: an
 * expired/garbage token never blocks checkout (base ADR decision 10).
 */
export async function submitCheckout(payload: CheckoutPayload, membershipToken?: string) {
  const path = "/api/checkout";
  // Re-validates the full payload right before it leaves the app — the
  // contact fields were already checked against CheckoutContactSchema
  // upstream (OrderForm.tsx), this catches a caller-side bug in the
  // rest of the shape (e.g. a missing idempotency_key) loudly, in dev,
  // instead of round-tripping to the backend to find out.
  const body = CheckoutPayloadSchema.parse(payload);
  const raw = await apiFetch<unknown>(path, { method: "POST", body, token: membershipToken });
  return parseResponse(CheckoutResultSchema, raw, "CheckoutResult", path);
}

/**
 * Bug fix, 2026-08-30: the storefront's Order Summary/Review Modal
 * "Total" never included the transaction fee — only the backend's real
 * charge (CheckoutService, at the moment of payment) did, so the
 * customer was always charged more than the number they saw before
 * clicking "Confirm & Pay" whenever the chosen channel had a nonzero
 * fee. This mirrors `previewVoucher()`'s read-only pattern (no Order,
 * no gateway call, no voucher lock) but covers the full breakdown —
 * package price (member-aware), transaction fee, voucher discount, and
 * the real total — computed by `CheckoutTotalService`, the exact same
 * formula the real charge uses (`CheckoutController::previewTotal()`).
 */
const MoneyWireSchema = z.object({ minor: z.number(), currency: z.string(), display: z.string() });

const CheckoutTotalPreviewSchema = z.object({
  /** ADR-118 V4: before the promo; `promo_discount_sen` is the RM saved. */
  selling_price_sen: z.number(),
  promo_discount_sen: z.number(),
  member_discount_percent: z.number().nullable(),
  voucher_discount_sen: z.number(),
  transaction_fee_sen: z.number(),
  final_amount_sen: z.number(),
  /** ADR-141: the card's saving against the Standard price; 0 without a card. */
  night_market_saving_sen: z.number().optional().default(0),
  /** ADR-022 2026-12-11 PayLater addendum, decision 9: the price after every discount, before the fee. */
  fee_base_sen: z.number(),
  /** Whether the chosen method takes this fee base; when not, the totals are without its fee. */
  channel_allowed: z.boolean(),
  // ADR-154 2026-12-14 4c addendum: each amount in the currency charged, ready to show.
  // Optional while both are sent; item 226 drops the `*_sen` keys.
  selling_price_money: MoneyWireSchema.optional(),
  promo_discount_money: MoneyWireSchema.optional(),
  voucher_discount_money: MoneyWireSchema.optional(),
  transaction_fee_money: MoneyWireSchema.optional(),
  final_amount_money: MoneyWireSchema.optional(),
  night_market_saving_money: MoneyWireSchema.optional(),
});

export type CheckoutTotalPreview = z.infer<typeof CheckoutTotalPreviewSchema>;

export interface CheckoutTotalPreviewParams {
  game_id: number;
  package_id: number;
  /** Optional: without one the preview has no fee and still gives `fee_base_sen`. */
  channel_code?: string;
  voucher_code?: string;
  customer_email?: string;
  customer_phone?: string;
  customer_phone_country?: string;
  /** ADR-118 V7: with a promo the server also needs who is buying (new-customer rule). */
  promo_code?: string;
  night_market_card_id?: number;
  player_id?: string;
  server_id?: string;
  joki?: JokiSelection;
}

export async function previewCheckoutTotal(params: CheckoutTotalPreviewParams, membershipToken?: string) {
  const path = "/api/checkout/preview-totals";
  const raw = await apiFetch<unknown>(path, { method: "POST", body: params, token: membershipToken });
  return parseResponse(CheckoutTotalPreviewSchema, raw, "CheckoutTotalPreview", path);
}

/**
 * Extracts a redirect URL from the gateway's `actions` shape — an array
 * of `{type, descriptor, value}` where `descriptor: "WEB_URL"` means
 * "send the browser here" (ChipGateway normalises CHIP's `checkout_url`
 * into exactly this). Also checks a flat `{desktop_web_checkout_url,
 * ...}` object shape, kept as a defensive fallback.
 */
export function extractCheckoutRedirectUrl(actions: unknown): string | null {
  if (Array.isArray(actions)) {
    const webAction = actions.find(
      (action): action is { descriptor?: unknown; value?: unknown } =>
        typeof action === "object" && action !== null && (action as { descriptor?: unknown }).descriptor === "WEB_URL",
    );
    const value = webAction?.value;
    if (typeof value === "string" && value.length > 0) return value;
    return null;
  }

  if (typeof actions === "object" && actions !== null) {
    const keys = ["desktop_web_checkout_url", "mobile_web_checkout_url", "web_checkout_url"];
    for (const key of keys) {
      const value = (actions as Record<string, unknown>)[key];
      if (typeof value === "string" && value.length > 0) return value;
    }
  }

  return null;
}
