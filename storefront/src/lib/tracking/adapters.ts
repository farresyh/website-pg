import { TIKTOK_PURCHASE_EVENT, type VendorKey } from "./vendors.ts";

/**
 * ADR-151 decisions 2, 5 and 11: the storefront's tracking events and how
 * each vendor receives them. Components only ever build a `TrackEvent`;
 * this file is the one place that knows GA4, Meta and TikTok names.
 *
 * Payload rule (decision 11): the amount the customer pays, MYR, the game
 * and package, and a promo/KOL code. Never cost, margin, email, phone,
 * Player ID or a voucher code. `adapters.test.ts` checks the keys.
 */

/** decision 6: what kind of order an item belongs to. */
export type OrderKind = "topup" | "night_market" | "joki" | "membership";

export interface TrackItem {
  gameSlug: string;
  gameName: string;
  /** Package name; absent on `view_item` (no package yet). */
  packageName?: string;
  kind: OrderKind;
}

export type TrackEvent =
  | { name: "page_view" }
  | { name: "view_item"; item: TrackItem }
  | { name: "player_check"; gameSlug: string; result: string }
  | { name: "add_to_cart"; item: TrackItem; valueRm: number }
  // ADR-154 2026-12-14 4c addendum: an amount from checkout is reported in the currency charged
  // (`currency`, default MYR); `valueRm` is then in that currency's major units.
  | { name: "begin_checkout"; item: TrackItem; valueRm: number; currency?: string; coupon: string | null; paymentType: string | null }
  | { name: "add_payment_info"; item: TrackItem; valueRm: number; currency?: string; coupon: string | null; paymentType: string | null; orderNumber: string }
  | { name: "purchase"; item: TrackItem; valueRm: number; currency?: string; coupon: string | null; orderNumber: string };

/** One call on a vendor global: `gtag(...args)`, `fbq(...args)`, `ttq.track(...)` / `ttq.page()`. */
export interface VendorCall {
  vendor: VendorKey;
  method: "gtag" | "fbq" | "ttq.track" | "ttq.page" | "clarity";
  args: unknown[];
}

const CURRENCY = "MYR";

/** One item id across every event, so GA4 item reports join view → purchase. */
function itemId(item: TrackItem): string {
  return item.packageName ? `${item.gameSlug}:${item.packageName}` : item.gameSlug;
}

function gaItem(item: TrackItem) {
  return {
    item_id: itemId(item),
    item_name: item.packageName ?? item.gameName,
    item_category: item.kind,
    item_category2: item.gameName,
  };
}

function money(valueRm: number, currency: string = CURRENCY) {
  return { value: Math.round(valueRm * 100) / 100, currency };
}

function withCoupon(coupon: string | null) {
  return coupon ? { coupon } : {};
}

function metaContent(item: TrackItem) {
  return { content_ids: [itemId(item)], content_name: item.packageName ?? item.gameName, content_type: "product" };
}

function tiktokContent(item: TrackItem) {
  return {
    contents: [{ content_id: itemId(item), content_name: item.packageName ?? item.gameName }],
    content_type: "product",
  };
}

/** Meta and TikTok standard names for the five funnel events (decision 5). */
const PAID_MEDIA_NAMES: Partial<Record<TrackEvent["name"], { meta: string; tiktok: string }>> = {
  view_item: { meta: "ViewContent", tiktok: "ViewContent" },
  add_to_cart: { meta: "AddToCart", tiktok: "AddToCart" },
  begin_checkout: { meta: "InitiateCheckout", tiktok: "InitiateCheckout" },
  add_payment_info: { meta: "AddPaymentInfo", tiktok: "AddPaymentInfo" },
  purchase: { meta: "Purchase", tiktok: TIKTOK_PURCHASE_EVENT },
};

/**
 * The vendor calls one event becomes, for the vendors that are on.
 *
 * - `page_view`: GA4 sends its own on load and on client navigation
 *   (enhanced measurement, decision 5), so only Meta and TikTok get it.
 * - `player_check`: GA4, and a Clarity tag so recordings can be filtered by
 *   the result (S8). Clarity gets nothing else: it records, it doesn't count.
 * - `purchase`: the order number is GA4's `transaction_id` and the Meta /
 *   TikTok event ID, so a server copy of the same purchase is dropped by
 *   the vendor (decision 9). `skipGa4Purchase` is set when the server owns
 *   GA4 purchase for the brand (decision 9, PR 2).
 */
export function vendorCalls(event: TrackEvent, enabled: ReadonlySet<VendorKey>, opts: { skipGa4Purchase?: boolean } = {}): VendorCall[] {
  const calls: VendorCall[] = [];
  const ga = (args: unknown[]) => enabled.has("ga4") && calls.push({ vendor: "ga4", method: "gtag", args });
  const fb = (args: unknown[]) => enabled.has("meta") && calls.push({ vendor: "meta", method: "fbq", args });
  const tt = (method: VendorCall["method"], args: unknown[]) => enabled.has("tiktok") && calls.push({ vendor: "tiktok", method, args });
  const cl = (args: unknown[]) => enabled.has("clarity") && calls.push({ vendor: "clarity", method: "clarity", args });

  switch (event.name) {
    case "page_view":
      fb(["track", "PageView"]);
      tt("ttq.page", []);
      return calls;
    case "player_check":
      ga(["event", "player_check", { game: event.gameSlug, result: event.result }]);
      cl(["set", "player_check", event.result]);
      return calls;
    case "view_item":
      ga(["event", "view_item", { currency: CURRENCY, items: [gaItem(event.item)] }]);
      break;
    case "add_to_cart":
      ga(["event", "add_to_cart", { ...money(event.valueRm), items: [gaItem(event.item)] }]);
      break;
    case "begin_checkout":
      ga(["event", "begin_checkout", { ...money(event.valueRm, event.currency), ...withCoupon(event.coupon), ...(event.paymentType ? { payment_type: event.paymentType } : {}), items: [gaItem(event.item)] }]);
      break;
    case "add_payment_info":
      ga(["event", "add_payment_info", { ...money(event.valueRm, event.currency), ...withCoupon(event.coupon), ...(event.paymentType ? { payment_type: event.paymentType } : {}), items: [gaItem(event.item)] }]);
      break;
    case "purchase":
      if (!opts.skipGa4Purchase) {
        ga(["event", "purchase", { transaction_id: event.orderNumber, ...money(event.valueRm, event.currency), ...withCoupon(event.coupon), items: [gaItem(event.item)] }]);
      }
      break;
  }

  const names = PAID_MEDIA_NAMES[event.name];
  if (!names || !("item" in event)) return calls;
  const value = "valueRm" in event ? money(event.valueRm, "currency" in event ? event.currency : undefined) : {};
  const eventId = "orderNumber" in event && event.name === "purchase" ? event.orderNumber : null;
  fb(["track", names.meta, { ...metaContent(event.item), ...value }, ...(eventId ? [{ eventID: eventId }] : [])]);
  tt("ttq.track", [names.tiktok, { ...tiktokContent(event.item), ...value }, ...(eventId ? [{ event_id: eventId }] : [])]);
  return calls;
}
