import { mock, test } from "node:test";
import assert from "node:assert/strict";
import { addMonthsToDateString, compareModeFor, isoToKlInput, klInputToIso, resolveDateRange } from "./date-range.ts";

test("a datetime-local value is Malaysia time, whatever the browser's timezone", () => {
  assert.equal(klInputToIso("2026-10-13T10:00"), "2026-10-13T02:00:00.000Z");
  assert.equal(klInputToIso("2026-10-14T07:59"), "2026-10-13T23:59:00.000Z");
  assert.equal(klInputToIso(""), null);
});

test("a stored UTC time loads back as the same Malaysia time, so a re-save changes nothing", () => {
  assert.equal(isoToKlInput("2026-10-13T02:00:00.000000Z"), "2026-10-13T10:00");
  assert.equal(isoToKlInput("2026-10-13T23:59:00.000000Z"), "2026-10-14T07:59");
  assert.equal(isoToKlInput(null), "");
  assert.equal(klInputToIso(isoToKlInput("2026-10-13T02:00:00.000000Z")), "2026-10-13T02:00:00.000Z");
});

test("Last month is the whole calendar month before today's, in Malaysia time", () => {
  // 2026-03-01 00:30 in KL is still February in UTC.
  mock.timers.enable({ apis: ["Date"], now: new Date("2026-02-28T16:30:00Z") });
  try {
    assert.deepEqual(resolveDateRange("last_month"), { from: "2026-02-01", to: "2026-02-28" });
  } finally {
    mock.timers.reset();
  }
  mock.timers.enable({ apis: ["Date"], now: new Date("2026-01-15T04:00:00Z") });
  try {
    assert.deepEqual(resolveDateRange("last_month"), { from: "2025-12-01", to: "2025-12-31" });
  } finally {
    mock.timers.reset();
  }
  assert.equal(compareModeFor("last_month"), "month_to_date");
});

test("a default voucher expiry keeps the day, clamps to a shorter month, and crosses the year (ADR-153)", () => {
  assert.equal(addMonthsToDateString("2026-12-07", 3), "2027-03-07");
  assert.equal(addMonthsToDateString("2026-11-30", 3), "2027-02-28");
  assert.equal(addMonthsToDateString("2027-11-30", 3), "2028-02-29");
});
