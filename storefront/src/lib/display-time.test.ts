import { test } from "node:test";
import assert from "node:assert/strict";
import { formatDisplayTime } from "./display-time.ts";

// ADR-147 decision 8: a UTC instant from the backend, shown in Malaysia time.
test("shows a UTC instant in Malaysia time, 24-hour", () => {
  assert.equal(formatDisplayTime("2026-11-22T17:30:00Z"), "01:30");
  assert.equal(formatDisplayTime("2026-11-22T04:05:00.000Z"), "12:05");
});
