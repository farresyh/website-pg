import { test } from "node:test";
import assert from "node:assert/strict";
import { safeNext } from "./next-path.ts";

test("sign-in returns only to a signed-in clipper path", () => {
  assert.equal(safeNext("/campaigns/12"), "/campaigns/12");
  assert.equal(safeNext("/earnings"), "/earnings");
  for (const bad of [null, "", "https://evil.example/", "//evil.example", "/campaigns/12/../../x", "/login", "/home"]) {
    assert.equal(safeNext(bad), "/dashboard", String(bad));
  }
});
