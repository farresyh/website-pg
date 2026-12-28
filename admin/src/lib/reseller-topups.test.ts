import { test } from "node:test";
import assert from "node:assert/strict";
import { daysLeftLabel, isRunningLow, lastTopupLabel } from "./reseller-topups.ts";
import type { ResellerTopups } from "./resellers";

const topups = (over: Partial<ResellerTopups>): ResellerTopups => ({
  last_at: null, last_sen: null, window_sen: 0, window_count: 0, not_paid_count: 0, days_left: null, ...over,
});

test("running low needs an active account and an order pace", () => {
  assert.equal(isRunningLow({ is_active: true, topups: topups({ days_left: 3 }) }), true);
  assert.equal(isRunningLow({ is_active: true, topups: topups({ days_left: 4 }) }), false);
  assert.equal(isRunningLow({ is_active: true, topups: topups({}) }), false);
  assert.equal(isRunningLow({ is_active: false, topups: topups({ days_left: 0 }) }), false);
});

test("the balance says how long it lasts, or that it cannot say", () => {
  const label = (days_left: number | null) => daysLeftLabel({ is_active: true, topups: topups({ days_left }) });
  assert.equal(label(0), "Less than a day left");
  assert.equal(label(1), "About 1 day left");
  assert.equal(label(12), "About 12 days left");
  assert.equal(label(400), "Over 30 days left");
  assert.equal(label(null), "Too few orders to say");
  assert.equal(daysLeftLabel({ is_active: false, topups: topups({ days_left: 2 }) }), null);
});

test("the last top-up counts Malaysia calendar days", () => {
  const now = Date.parse("2026-12-28T01:00:00Z"); // 09:00 in KL
  const at = (iso: string) => lastTopupLabel(topups({ last_at: iso, last_sen: 10000 }), now);
  assert.equal(at("2026-12-27T17:00:00Z"), "today, RM 100.00"); // 01:00 the same KL day
  assert.equal(at("2026-12-27T15:00:00Z"), "yesterday, RM 100.00"); // 23:00 the day before
  assert.equal(at("2026-12-20T01:00:00Z"), "8 days ago, RM 100.00");
});
