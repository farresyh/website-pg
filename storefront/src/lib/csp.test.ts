import { test } from "node:test";
import assert from "node:assert/strict";
import { buildCsp } from "./csp.ts";
import { VENDORS } from "./tracking/vendors.ts";

// ADR-151 decision 3: a vendor's hosts can't be missing from the policy.

function directive(csp: string, name: string): string[] {
  const found = csp.split("; ").find((d) => d.startsWith(`${name} `));
  assert.ok(found, `no ${name}`);
  return found.split(" ").slice(1);
}

const prod = buildCsp({ isDev: false, apiOrigin: "https://api.pekangame.space" });

test("every tracking vendor's hosts are in the matching directive", () => {
  for (const [vendor, hosts] of Object.entries(VENDORS)) {
    for (const host of hosts.script) assert.ok(directive(prod, "script-src").includes(host), `${vendor} script ${host}`);
    for (const host of hosts.connect) assert.ok(directive(prod, "connect-src").includes(host), `${vendor} connect ${host}`);
    for (const host of hosts.img) assert.ok(directive(prod, "img-src").includes(host), `${vendor} img ${host}`);
  }
});

test("Meta's pixel endpoint is allowed (it was blocked before ADR-151)", () => {
  assert.ok(directive(prod, "img-src").includes("https://www.facebook.com"));
});

test("the API origin is reachable and eval is dev-only", () => {
  assert.ok(directive(prod, "connect-src").includes("https://api.pekangame.space"));
  assert.ok(!directive(prod, "script-src").includes("'unsafe-eval'"));
  assert.ok(directive(buildCsp({ isDev: true, apiOrigin: null }), "script-src").includes("'unsafe-eval'"));
});
