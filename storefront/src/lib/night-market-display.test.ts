import { test } from "node:test";
import assert from "node:assert/strict";
import { cardBadge, cardReason, isOpen, opensTonight, timeLeft } from "./night-market-display.ts";
import type { NightMarketCard } from "./night-market.ts";

const card = (kind: NightMarketCard["kind"]): NightMarketCard => ({
  id: 1,
  game: { id: 1, name: "MLBB", slug: "mlbb", image_url: null },
  package: { id: 1, name: "172 Diamonds" },
  is_upsize: kind === "upsize",
  kind,
  status: "available",
  buyable: true,
  normal_price_sen: 1290,
  price_sen: 1115,
  saving_sen: 175,
  revealed: true,
});

test("each kind of card says why it was dealt", () => {
  assert.equal(cardReason(card("upsize")), "One size up from your usual");
  assert.equal(cardReason(card("usual")), "Because you often top up MLBB");
  assert.equal(cardReason(card("try")), "Popular this week");
  assert.equal(cardBadge(card("upsize")), "Bigger pack");
  assert.equal(cardBadge(card("try")), "Try this");
  assert.equal(cardBadge(card("usual")), null);
});

test("the window is Friday 20:00 to Sunday 23:59 Malaysia", () => {
  // Friday 27 Nov 2026: 19:59 MYT = 11:59 UTC.
  assert.equal(isOpen(new Date("2026-11-27T11:59:00Z")), false);
  assert.equal(isOpen(new Date("2026-11-27T12:00:00Z")), true);
  // Sunday 23:59 MYT open, Monday 00:00 MYT closed.
  assert.equal(isOpen(new Date("2026-11-29T15:59:00Z")), true);
  assert.equal(isOpen(new Date("2026-11-29T16:00:00Z")), false);
});

test("the banner shows Friday 16:00 to 20:00 Malaysia only", () => {
  assert.equal(opensTonight(new Date("2026-11-27T07:59:00Z")), false);
  assert.equal(opensTonight(new Date("2026-11-27T08:00:00Z")), true);
  assert.equal(opensTonight(new Date("2026-11-27T12:00:00Z")), false);
});

test("time left counts down and stops at zero", () => {
  const now = Date.parse("2026-11-27T12:00:00Z");
  assert.deepEqual(timeLeft("2026-11-29T16:00:00Z", now), { days: 2, hours: 4, minutes: 0, done: false });
  assert.deepEqual(timeLeft("2026-11-27T11:00:00Z", now), { days: 0, hours: 0, minutes: 0, done: true });
});
