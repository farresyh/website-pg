import { test } from "node:test";
import assert from "node:assert/strict";
import { formatCharge, formatRm, formatRmGrouped, formatSupplierAmount, formatSupplierNumber } from "./money.ts";

test("formatRm: two decimals, no thousands separator", () => {
  assert.deepEqual([0, 5, 123450, -250].map(formatRm), ["RM 0.00", "RM 0.05", "RM 1234.50", "RM -2.50"]);
});

test("formatRmGrouped: two decimals with a thousands separator", () => {
  assert.deepEqual([0, 5, 123450, -250].map(formatRmGrouped), ["RM 0.00", "RM 0.05", "RM 1,234.50", "RM -2.50"]);
});

test("formatCharge: minor units, two decimals, RM without a space", () => {
  assert.equal(formatCharge(336, "SGD"), "SGD 3.36");
  assert.equal(formatCharge(123450, "PHP"), "PHP 1234.50");
  assert.equal(formatCharge(336, "MYR"), "RM3.36");
});

test("a supplier's amount is in whole units; IDR has no decimals", () => {
  assert.equal(formatSupplierAmount("3700000.00", "IDR"), "IDR 3,700,000");
  assert.equal(formatSupplierAmount(1234.5, "MYR"), "MYR 1,234.50");
  assert.equal(formatSupplierNumber("-3700000", "IDR"), "-3,700,000");
});
