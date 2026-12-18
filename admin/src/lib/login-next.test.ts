import { test } from "node:test";
import assert from "node:assert/strict";
import { safeLoginNext } from "./login-next.ts";

const api = "https://api.pekangame.space";

test("follows only the API's own OAuth authorize page", () => {
  assert.equal(safeLoginNext(`${api}/oauth/authorize?client_id=1&state=x`, api), `${api}/oauth/authorize?client_id=1&state=x`);
  for (const bad of [
    null,
    "",
    "/oauth/authorize",
    "https://evil.test/oauth/authorize",
    "https://api.pekangame.space.evil.test/oauth/authorize",
    `${api}/api/orders`,
    `https://user:pw@api.pekangame.space/oauth/authorize`,
    "javascript:alert(1)",
  ]) {
    assert.equal(safeLoginNext(bad, api), null, String(bad));
  }
});
