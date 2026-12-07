import { test } from "node:test";
import assert from "node:assert/strict";
import { comparePlans, freePackage, perDayCeilingSen } from "./membership-calculator.ts";

const santai = { id: 1, name: "Pass Santai", feeRm: 6.9, lowestChargeRm: 6.97, quotaRm: 335, realSavingsPercent: 6.5 };
const sultan = { id: 2, name: "Pass Sultan", feeRm: 19.9, lowestChargeRm: 20.1, quotaRm: 605, realSavingsPercent: 9.1 };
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

test("the hero's per-day line and the free package", () => {
  assert.equal(perDayCeilingSen(6.9), 25);
  assert.equal(perDayCeilingSen(7.5), 30);
  const examples = [
    { gameName: "MLBB", packageName: "Weekly Pass", regularRm: 10.59, memberRm: [] },
    { gameName: "MLBB", packageName: "172 Diamonds", regularRm: 13.5, memberRm: [] },
  ];
  assert.equal(freePackage(examples, 12.53)?.packageName, "Weekly Pass");
  assert.equal(freePackage(examples, 7.2), null);
});
