import { test } from "node:test";
import assert from "node:assert/strict";
import { tryAgainHref } from "./try-again.ts";

const uid = { game: { slug: "mobile-legends" }, package_id: 42, fulfilment_kind: "uid" as const, player_id: "123456", server_id: "1234" };

test("Try Again carries the package and the player to the game page", () => {
  assert.equal(tryAgainHref(uid), "/order/mobile-legends?package=42&player_id=123456&server_id=1234");
});

test("a login order never puts its identifier in the URL (ADR-125)", () => {
  assert.equal(tryAgainHref({ ...uid, fulfilment_kind: "login", player_id: "ro***@mail.com", server_id: null }), "/order/mobile-legends?package=42");
});

test("an older order without a package id still prefills the player", () => {
  assert.equal(tryAgainHref({ ...uid, package_id: undefined, server_id: null }), "/order/mobile-legends?player_id=123456");
});

test("no game, no link", () => {
  assert.equal(tryAgainHref({ ...uid, game: null }), null);
});

test("the status page has no prefix, so Try Again goes to the order's own region (ADR-154 PR 7b, point 4)", () => {
  assert.equal(tryAgainHref({ ...uid, region: "SG" }), "/sg/order/mobile-legends?package=42&player_id=123456&server_id=1234");
  assert.equal(tryAgainHref({ ...uid, region: "MY" }), "/order/mobile-legends?package=42&player_id=123456&server_id=1234");
  assert.equal(tryAgainHref({ ...uid, region: "XX" }), "/order/mobile-legends?package=42&player_id=123456&server_id=1234");
});
