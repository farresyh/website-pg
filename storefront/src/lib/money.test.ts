import { test } from "node:test";
import assert from "node:assert/strict";
import { currencySymbol, formatMoney, toMinor } from "./money.ts";

test("formats minor units in the currency, two decimals, thousands grouped as the API's display", () => {
  assert.equal(formatMoney(1050), "RM10.50");
  assert.equal(formatMoney(123456, "MYR"), "RM1,234.56");
  assert.equal(formatMoney(0), "RM0.00");
});

test("a negative amount carries its sign before the symbol", () => {
  assert.equal(formatMoney(-250), "-RM2.50");
});

test("compact drops .00 from a whole amount only", () => {
  assert.equal(formatMoney(10000, "MYR", { compact: true }), "RM100");
  assert.equal(formatMoney(150, "MYR", { compact: true }), "RM1.50");
});

test("the symbol alone, for an input's prefix", () => {
  assert.equal(currencySymbol(), "RM");
});

test("toMinor rounds a decimal amount to the nearest minor unit", () => {
  assert.equal(toMinor(10.5), 1050);
  assert.equal(toMinor(1.005), 101);
  assert.equal(toMinor(0.1 + 0.2), 30);
});

test("Singapore and Philippine amounts get their own symbol (ADR-154 PR 4c)", () => {
  assert.equal(formatMoney(336, "SGD"), "S$3.36");
  assert.equal(formatMoney(10000, "PHP"), "₱100.00");
});
