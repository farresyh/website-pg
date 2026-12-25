import { test } from "node:test";
import assert from "node:assert/strict";
import { formatRm, formatRmGrouped } from "./money.ts";

test("formatRm: two decimals, no thousands separator", () => {
  assert.deepEqual([0, 5, 123450, -250].map(formatRm), ["RM 0.00", "RM 0.05", "RM 1234.50", "RM -2.50"]);
});

test("formatRmGrouped: two decimals with a thousands separator", () => {
  assert.deepEqual([0, 5, 123450, -250].map(formatRmGrouped), ["RM 0.00", "RM 0.05", "RM 1,234.50", "RM -2.50"]);
});
