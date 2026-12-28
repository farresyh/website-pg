import { test } from "node:test";
import assert from "node:assert/strict";
import { isServedPath, parseServedList, type ServedList } from "./served-path.ts";

const served: ServedList = {
  games: ["mobile-legends-malaysia", "free-fire-malaysia"],
  check_id: ["mobile-legends"],
  capabilities: { membership: true, joki: false, night_market: false, price_list: true, check_id: true, partnership: true },
};

test("a game page exists only for a game the brand serves in the region", () => {
  assert.equal(isServedPath("/order/mobile-legends-malaysia", served), true);
  assert.equal(isServedPath("/order/mobile-legends-malaysia/", served), true);
  assert.equal(isServedPath("/order/no-such-game", served), false);
});

test("the order status page is never a game", () => {
  assert.equal(isServedPath("/order/status", served), true);
  assert.equal(isServedPath("/order/status/PG123", served), true);
});

test("a feature page follows its capability", () => {
  assert.equal(isServedPath("/membership", served), true);
  assert.equal(isServedPath("/joki", served), false);
  assert.equal(isServedPath("/night-market", served), false);
  assert.equal(isServedPath("/price-list", served), true);
  assert.equal(isServedPath("/partnership", served), true);
  assert.equal(isServedPath("/partnership", { ...served, capabilities: { ...served.capabilities, partnership: undefined } }), false);
});

test("a check-id page needs the capability and a listed family", () => {
  assert.equal(isServedPath("/check-id", served), true);
  assert.equal(isServedPath("/check-id/mobile-legends", served), true);
  assert.equal(isServedPath("/check-id/no-such-xyz", served), false);
  assert.equal(isServedPath("/check-id/mobile-legends", { ...served, capabilities: { ...served.capabilities, check_id: false } }), false);
});

test("a path the list does not govern is served", () => {
  for (const path of ["/", "/about-us", "/track-order", "/terms", "/order"]) {
    assert.equal(isServedPath(path, served), true, path);
  }
});

test("an answer that is not a served list is null, so the page is served", () => {
  assert.equal(parseServedList({ ok: true }), null);
  assert.equal(parseServedList(null), null);
  assert.equal(parseServedList({ served: { games: [], check_id: [] } }), null);
  assert.deepEqual(parseServedList({ ok: true, served }), served);
});
