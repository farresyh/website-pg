import assert from "node:assert/strict";
import { test } from "node:test";
import { heroSlideState } from "./hero-slide-state.ts";

const now = new Date("2026-12-28T04:00:00Z");
const state = (is_active: boolean, starts_at: string | null, ends_at: string | null) =>
  heroSlideState({ is_active, starts_at, ends_at }, now).label;

test("the schedule and the switch decide what customers see", () => {
  assert.equal(state(true, null, null), "Live");
  assert.equal(state(true, "2026-12-28T04:00:00Z", "2026-12-28T04:00:00Z"), "Live");
  assert.equal(state(true, "2026-12-29T00:00:00Z", null), "Scheduled");
  assert.equal(state(true, null, "2026-12-27T00:00:00Z"), "Ended");
  assert.equal(state(false, null, null), "Hidden");
});
