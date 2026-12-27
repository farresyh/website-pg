import assert from "node:assert/strict";
import { test } from "node:test";
import { holdsAcrossPayout } from "./payout-hold.ts";

const now = new Date("2026-12-10T04:00:00Z");

test("a promo still open on the 1st, Malaysia time, delays part of a payout", () => {
  assert.equal(holdsAcrossPayout("2026-12-31T15:59:00Z", now), false); // 23:59 on the 31st
  assert.equal(holdsAcrossPayout("2026-12-31T16:00:00Z", now), false); // midnight: closed before the payout
  assert.equal(holdsAcrossPayout("2026-12-31T17:00:00Z", now), true); // 01:00 on the 1st
  assert.equal(holdsAcrossPayout("2027-02-05T00:00:00Z", now), true);
  assert.equal(holdsAcrossPayout(null, now), false);
});
