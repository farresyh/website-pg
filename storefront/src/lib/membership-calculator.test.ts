import { test } from "node:test";
import assert from "node:assert/strict";
import { comparePlans, perDayCeilingSen, rewardAmount } from "./membership-calculator.ts";

const rm = (minor: number) => ({ minor, currency: "MYR", display: "" });
const santai = { id: 1, name: "Pass Santai", fee: rm(690), lowestCharge: rm(697), quota: rm(33500), realSavingsPercent: 6.5 };
const sultan = { id: 2, name: "Pass Sultan", fee: rm(1990), lowestCharge: rm(2010), quota: rm(60500), realSavingsPercent: 9.1 };
const r = (n: number) => Math.round(n * 100) / 100;

test("RM300: both under their quota, Santai is the cheapest month", () => {
  const { estimates, best } = comparePlans([santai, sultan], 300);
  assert.deepEqual(estimates.map((e) => r(e.paidRm)), [287.47, 292.8]);
  assert.equal(best?.plan.id, 1);
});

test("RM600: Santai stops at its RM335 quota, Sultan wins", () => {
  const { estimates, best } = comparePlans([santai, sultan], 600);
  assert.deepEqual(estimates.map((e) => r(e.savingRm)), [23.29, 54.6]);
  assert.equal(best?.plan.id, 2);
});

test("RM100: no pass pays for itself, and each says when it would", () => {
  const { estimates, best } = comparePlans([santai, sultan], 100);
  assert.equal(best, null);
  assert.deepEqual(estimates.map((e) => e.breakEvenRm), [108, 221]);
});

test("the hero's per-day line", () => {
  assert.equal(perDayCeilingSen(690), 25);
  assert.equal(perDayCeilingSen(750), 30);
});

test("a saving as free diamonds, the design's examples", () => {
  // MLBB Malaysia at regular price (production, 2026-12-07).
  const reward = { unit: "Diamonds", packages: [[345, 26.73], [140, 10.65], [70, 5.32], [56, 4.3], [14, 1.07]].map(([amount, regularRm]) => ({ amount, regularRm })) };
  assert.equal(rewardAmount(reward, 12.53), 154); // 140 + 14
  assert.equal(rewardAmount(reward, 7.2), 84); // 70 + 14
  assert.equal(rewardAmount(reward, 0.5), 0);
});
