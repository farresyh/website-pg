import { test } from "node:test";
import assert from "node:assert/strict";
import { formatCutoff } from "./cutoff.ts";

// ADR-147: minutes of the day (WIB) shown padded, wrapping midnight as given.
test("formats a cutoff padded, and none as null", () => {
  assert.equal(formatCutoff({ cutoff_start_min: 1380, cutoff_end_min: 30 }), "23:00–00:30 WIB");
  assert.equal(formatCutoff({ cutoff_start_min: 0, cutoff_end_min: 300 }), "00:00–05:00 WIB");
  assert.equal(formatCutoff({ cutoff_start_min: null, cutoff_end_min: null }), null);
});
