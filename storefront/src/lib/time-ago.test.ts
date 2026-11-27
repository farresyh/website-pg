import { test } from "node:test";
import assert from "node:assert/strict";
import { timeAgo } from "./time-ago.ts";

// ADR-141 decision 34: the ticker states each order's real age, however old.

const now = Date.parse("2026-11-27T12:00:00Z");
const ago = (ms: number) => new Date(now - ms).toISOString();
const MIN = 60_000;

test("under a minute reads just now, and a clock skew never goes negative", () => {
  assert.equal(timeAgo(ago(20_000), now), "just now");
  assert.equal(timeAgo(ago(-5 * MIN), now), "just now");
});

test("minutes, then hours, then days", () => {
  assert.equal(timeAgo(ago(3 * MIN), now), "3 min ago");
  assert.equal(timeAgo(ago(59 * MIN), now), "59 min ago");
  assert.equal(timeAgo(ago(60 * MIN), now), "1 hour ago");
  assert.equal(timeAgo(ago(6 * 60 * MIN + 40 * MIN), now), "6 hours ago");
  assert.equal(timeAgo(ago(24 * 60 * MIN), now), "1 day ago");
  assert.equal(timeAgo(ago(3 * 24 * 60 * MIN), now), "3 days ago");
});
