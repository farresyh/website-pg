import { test } from "node:test";
import assert from "node:assert/strict";
import { vendorCalls, type TrackEvent, type TrackItem } from "./adapters.ts";
import type { VendorKey } from "./vendors.ts";

// ADR-151 decisions 5, 9 and 11.

const all = new Set<VendorKey>(["ga4", "meta", "tiktok"]);
const item: TrackItem = { gameSlug: "mlbb-my", gameName: "Mobile Legends Malaysia", packageName: "86 Diamonds", kind: "topup" };
const purchase: TrackEvent = { name: "purchase", item, value: 5.3, currency: "MYR", coupon: "KLUQ", orderNumber: "PG-ABC123" };

const funnel: TrackEvent[] = [
  { name: "page_view" },
  { name: "view_item", item: { ...item, packageName: undefined }, currency: "MYR" },
  { name: "player_check", gameSlug: "mlbb-my", result: "valid" },
  { name: "add_to_cart", item, value: 5, currency: "MYR" },
  { name: "begin_checkout", item, value: 5.3, currency: "MYR", coupon: "KLUQ", paymentType: "FPX" },
  { name: "add_payment_info", item, value: 5.3, currency: "MYR", coupon: "KLUQ", paymentType: "FPX", orderNumber: "PG-ABC123" },
  purchase,
];

test("a vendor that is off gets no call", () => {
  for (const event of funnel) {
    assert.deepEqual(vendorCalls(event, new Set()), []);
    assert.ok(vendorCalls(event, new Set(["ga4"])).every((c) => c.vendor === "ga4"));
  }
});

test("page_view goes to Meta and TikTok only: GA4 sends its own", () => {
  const calls = vendorCalls({ name: "page_view" }, all);
  assert.deepEqual(calls.map((c) => [c.vendor, c.method, c.args[1] ?? null]), [
    ["meta", "fbq", "PageView"],
    ["tiktok", "ttq.page", null],
  ]);
});

test("player_check goes to GA4 only (S8)", () => {
  const calls = vendorCalls({ name: "player_check", gameSlug: "mlbb-my", result: "invalid" }, all);
  assert.deepEqual(calls, [{ vendor: "ga4", method: "gtag", args: ["event", "player_check", { game: "mlbb-my", result: "invalid" }] }]);
});

test("the five funnel events map to the standard Meta and TikTok names", () => {
  const names = (e: TrackEvent) => vendorCalls(e, all).filter((c) => c.vendor !== "ga4").map((c) => c.args[c.vendor === "meta" ? 1 : 0]);
  assert.deepEqual(names(funnel[1]), ["ViewContent", "ViewContent"]);
  assert.deepEqual(names(funnel[3]), ["AddToCart", "AddToCart"]);
  assert.deepEqual(names(funnel[4]), ["InitiateCheckout", "InitiateCheckout"]);
  assert.deepEqual(names(funnel[5]), ["AddPaymentInfo", "AddPaymentInfo"]);
  assert.deepEqual(names(purchase), ["Purchase", "CompletePayment"]);
});

test("purchase carries the order number as GA4 transaction_id and the Meta/TikTok event ID", () => {
  const [ga, fb, tt] = vendorCalls(purchase, all);
  assert.deepEqual(ga.args, [
    "event",
    "purchase",
    {
      transaction_id: "PG-ABC123",
      value: 5.3,
      currency: "MYR",
      coupon: "KLUQ",
      items: [{ item_id: "mlbb-my:86 Diamonds", item_name: "86 Diamonds", item_category: "topup", item_category2: "Mobile Legends Malaysia" }],
    },
  ]);
  assert.deepEqual(fb.args[3], { eventID: "PG-ABC123" });
  assert.deepEqual(tt.args[2], { event_id: "PG-ABC123" });
});

test("only purchase carries an event ID", () => {
  for (const event of funnel.filter((e) => e.name !== "purchase")) {
    for (const call of vendorCalls(event, all)) {
      assert.ok(!JSON.stringify(call.args).includes("eventID"));
      assert.ok(!JSON.stringify(call.args).includes("event_id"));
    }
  }
});

test("when the server owns GA4 purchase, the browser skips it but still sends Meta/TikTok", () => {
  const calls = vendorCalls(purchase, all, { skipGa4Purchase: true });
  assert.deepEqual(calls.map((c) => c.vendor), ["meta", "tiktok"]);
});

test("one item id across the funnel, so GA4 joins view to purchase", () => {
  const ids = funnel
    .filter((e) => e.name === "add_to_cart" || e.name === "begin_checkout" || e.name === "purchase")
    .map((e) => (vendorCalls(e, new Set(["ga4"]))[0].args[2] as { items: { item_id: string }[] }).items[0].item_id);
  assert.deepEqual(new Set(ids), new Set(["mlbb-my:86 Diamonds"]));
});

test("no payload ever names cost, margin, contact details, the Player ID or a voucher", () => {
  const forbidden = /cost|margin|profit|email|phone|player_id|voucher/i;
  for (const event of funnel) {
    for (const call of vendorCalls(event, all)) {
      const keys = JSON.stringify(call.args).match(/"([a-z_A-Z0-9]+)":/g) ?? [];
      for (const key of keys) assert.doesNotMatch(key, forbidden, `${event.name} → ${call.vendor} sends ${key}`);
    }
  }
});

test("a missing coupon is left out, not sent empty", () => {
  const ga = vendorCalls({ ...purchase, coupon: null }, new Set(["ga4"]))[0];
  assert.ok(!("coupon" in (ga.args[2] as object)));
});

test("Clarity only gets the player_check tag: it records, it doesn't count", () => {
  const withClarity = new Set<VendorKey>(["clarity"]);
  for (const event of funnel) {
    const calls = vendorCalls(event, withClarity);
    if (event.name === "player_check") assert.deepEqual(calls, [{ vendor: "clarity", method: "clarity", args: ["set", "player_check", "valid"] }]);
    else assert.deepEqual(calls, [], `${event.name} must not reach Clarity`);
  }
});

test("a foreign purchase is reported in the currency paid (ADR-154 PR 4c)", () => {
  const calls = vendorCalls({ ...purchase, value: 3.36, currency: "SGD" } as TrackEvent, all);
  const sent = calls.filter((c) => JSON.stringify(c.args).includes("3.36"));
  assert.ok(sent.length >= 3, "GA4, Meta and TikTok each carry the value");
  for (const call of sent) assert.ok(JSON.stringify(call.args).includes('"currency":"SGD"'), `${call.vendor} keeps SGD`);
});
