import { test } from "node:test";
import assert from "node:assert/strict";
import { currencySymbol, formatIn, formatMoney, toMajor, toMinor } from "./money.ts";

test("formats minor units in the currency, two decimals, thousands grouped as the API's display", () => {
  assert.equal(formatMoney(1050, "MYR"), "RM10.50");
  assert.equal(formatMoney(123456, "MYR"), "RM1,234.56");
  assert.equal(formatMoney(0, "MYR"), "RM0.00");
});

test("a negative amount carries the backend's minus sign before the symbol", () => {
  assert.equal(formatMoney(-250, "MYR"), "−RM2.50");
});

test("a currency we do not sell in shows its code, never ringgit (PR 7-prep C3)", () => {
  assert.equal(formatIn("USD", 1050), "USD 10.50");
  assert.equal(formatIn("SGD", 1050), "S$10.50");
});

test("matches the display the backend writes for the same amount", () => {
  // App\\Support\\Money::format, CustomerMoneyAndQrTest::test_money_is_formatted_once_for_every_currency.
  assert.equal(formatMoney(123450, "MYR"), "RM1,234.50");
  assert.equal(formatMoney(336, "SGD"), "S$3.36");
  assert.equal(formatMoney(15300, "PHP"), "₱153.00");
  assert.equal(formatMoney(-50, "MYR"), "−RM0.50");
});

test("compact drops .00 from a whole amount only", () => {
  assert.equal(formatMoney(10000, "MYR", { compact: true }), "RM100");
  assert.equal(formatMoney(150, "MYR", { compact: true }), "RM1.50");
});

test("the symbol alone, for an input's prefix", () => {
  assert.equal(currencySymbol("MYR"), "RM");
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

test("an amount in major units, for tracking values and JSON-LD (ADR-154 PR 7b)", () => {
  assert.equal(toMajor({ minor: 1250, currency: "SGD" }), 12.5);
  assert.equal(toMajor({ minor: 15300, currency: "PHP" }), 153);
});
