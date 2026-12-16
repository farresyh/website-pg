import { test } from "node:test";
import assert from "node:assert/strict";
import { comparePlans, perDayCeilingMinor, rewardAmount } from "./membership-calculator.ts";

const rm = (minor: number) => ({ minor, currency: "MYR", display: "" });
const santai = { id: 1, name: "Pass Santai", fee: rm(690), lowestCharge: rm(697), quota: rm(33500), realSavingsPercent: 6.5 };
const sultan = { id: 2, name: "Pass Sultan", fee: rm(1990), lowestCharge: rm(2010), quota: rm(60500), realSavingsPercent: 9.1 };
const r = (n: number) => Math.round(n * 100) / 100;

test("RM300: both under their quota, Santai is the cheapest month", () => {
  const { estimates, best } = comparePlans([santai, sultan], 300);
  assert.deepEqual(estimates.map((e) => r(e.paid)), [287.47, 292.8]);
  assert.equal(best?.plan.id, 1);
});

test("RM600: Santai stops at its RM335 quota, Sultan wins", () => {
  const { estimates, best } = comparePlans([santai, sultan], 600);
  assert.deepEqual(estimates.map((e) => r(e.saving)), [23.29, 54.6]);
  assert.equal(best?.plan.id, 2);
});

test("RM100: no pass pays for itself, and each says when it would", () => {
  const { estimates, best } = comparePlans([santai, sultan], 100);
  assert.equal(best, null);
  assert.deepEqual(estimates.map((e) => e.breakEven), [108, 221]);
});

test("the hero's per-day line", () => {
  assert.equal(perDayCeilingMinor(690), 25);
  assert.equal(perDayCeilingMinor(750), 30);
});

test("a saving as free diamonds, the design's examples", () => {
  // MLBB Malaysia at regular price (production, 2026-12-07).
  const reward = { unit: "Diamonds", packages: [[345, 2673], [140, 1065], [70, 532], [56, 430], [14, 107]].map(([amount, minor]) => ({ amount, regular: rm(minor) })) };
  assert.equal(rewardAmount(reward, 1253), 154); // 140 + 14
  assert.equal(rewardAmount(reward, 720), 84); // 70 + 14
  assert.equal(rewardAmount(reward, 50), 0);
});

test("abroad the same maths runs in the offer's currency (ADR-154 PR 7b, point 16)", () => {
  const sgd = (minor: number) => ({ minor, currency: "SGD", display: "" });
  const pass = { id: 3, name: "Pass", fee: sgd(215), lowestCharge: sgd(220), quota: sgd(10400), realSavingsPercent: 6.5 };
  const { estimates } = comparePlans([pass], 95);
  assert.equal(r(estimates[0].charge), 2.2);
  assert.equal(r(estimates[0].saving), 6.18);
});
