import { test } from "node:test";
import assert from "node:assert/strict";
import { clipWorthSen } from "./money.ts";

test("a clip's worth follows the server's rule: minimum, then from the first view, up to the cap", () => {
  const worth = (views: number) => clipWorthSen(views, 100, 5_000, 10_000);
  assert.deepEqual([4_999, 5_000, 12_480, 99_999, 100_000, 400_000].map(worth), [0, 500, 1_248, 9_999, 10_000, 10_000]);
  assert.equal(clipWorthSen(3_001, 200, 0, 0), 600);
});
