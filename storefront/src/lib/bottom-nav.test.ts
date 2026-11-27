import { test } from "node:test";
import assert from "node:assert/strict";
import { bottomNavModel, isCheckoutPath, isDrawerActive, isEntryActive, type BottomNavInput } from "./bottom-nav.ts";

// ADR-123 2026-11-27 addendum: [Home, Membership?] · centre Menu · [Support];
// Track Order leaves the bar for the Menu drawer.

const owned: BottomNavInput = {
  membershipEnabled: true,
  nightMarketEnabled: false,
  supportHref: "https://wa.me/601112345150?text=Salam",
  jokiEnabled: true,
  checkIdEnabled: true,
  priceListEnabled: true,
};
const thirdParty: BottomNavInput = { ...owned, membershipEnabled: false, jokiEnabled: false };

const ids = (entries: { id: string }[]) => entries.map((e) => e.id);

test("an owned brand's bar is Home, Membership | Support", () => {
  const model = bottomNavModel(owned);
  assert.deepEqual(ids(model.left), ["home", "membership"]);
  assert.deepEqual(ids(model.right), ["support"]);
  assert.equal(model.right[0].href, owned.supportHref);
  assert.equal(model.right[0].external, true);
});

test("a brand without membership keeps only Home on the left", () => {
  assert.deepEqual(ids(bottomNavModel(thirdParty).left), ["home"]);
});

test("Track Order is in the drawer, never in the bar, when support is set", () => {
  const model = bottomNavModel(owned);
  assert.ok(!ids([...model.left, ...model.right]).includes("track-order"));
  assert.equal(model.drawer[0].entries[0].id, "track-order");
});

test("without a support number Track Order fills the right pill", () => {
  assert.deepEqual(ids(bottomNavModel({ ...owned, supportHref: null }).right), ["track-order"]);
});

test("the drawer groups Menu then Info, Menu entries following their switches", () => {
  const model = bottomNavModel(owned);
  assert.deepEqual(model.drawer.map((g) => g.title), ["Menu", "Info"]);
  assert.deepEqual(ids(model.drawer[0].entries), ["track-order", "joki", "check-id", "price-list"]);
  assert.deepEqual(ids(model.drawer[1].entries), ["about-us", "terms", "refund-policy", "privacy"]);
  assert.deepEqual(
    ids(bottomNavModel({ ...thirdParty, checkIdEnabled: false, priceListEnabled: false }).drawer[0].entries),
    ["track-order"],
  );
});

test("an order's status page counts as Track Order, and makes the Menu button active", () => {
  const model = bottomNavModel(owned);
  const trackOrder = model.drawer[0].entries[0];
  assert.ok(isEntryActive("/order/status/PG123", trackOrder));
  assert.ok(isEntryActive("/track-order", trackOrder));
  assert.ok(isDrawerActive("/order/status/PG123", model));
  assert.ok(isDrawerActive("/privacy", model));
  assert.ok(!isDrawerActive("/", model));
  assert.ok(!isDrawerActive("/membership", model));
});

test("Home is active only on the home page; an external link never is", () => {
  const model = bottomNavModel(owned);
  assert.ok(isEntryActive("/", model.left[0]));
  assert.ok(!isEntryActive("/membership", model.left[0]));
  assert.ok(!isEntryActive(owned.supportHref!, model.right[0]));
});

test("the bar hides on checkouts but not on an order's status page", () => {
  assert.ok(isCheckoutPath("/order/mobile-legends"));
  assert.ok(isCheckoutPath("/joki"));
  assert.ok(!isCheckoutPath("/order/status/PG123"));
  assert.ok(!isCheckoutPath("/"));
});

// ADR-141 decision 30: Home · Membership · [Night Market] · Menu · Support.
test("with Night Market the centre is Night Market and Menu joins the right pill", () => {
  const model = bottomNavModel({ ...owned, nightMarketEnabled: true });
  assert.equal(model.center?.id, "night-market");
  assert.equal(model.center?.href, "/night-market");
  assert.deepEqual(ids(model.left), ["home", "membership"]);
  assert.deepEqual(ids(model.right), ["menu", "support"]);
  assert.equal(isEntryActive("/night-market", model.center!), true);
  assert.equal(isEntryActive("/", model.right[0]), false);
});

test("without Night Market the centre stays the Menu button", () => {
  assert.equal(bottomNavModel(owned).center, null);
  assert.deepEqual(ids(bottomNavModel({ ...owned, nightMarketEnabled: true, supportHref: null }).right), ["menu"]);
});
