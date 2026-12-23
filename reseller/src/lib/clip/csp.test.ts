import { test } from "node:test";
import assert from "node:assert/strict";
import nextConfig from "../../../next.config.ts";

/** The policy a page gets: the last matching entry wins, as Next applies them. */
async function policy(host: string): Promise<string> {
  const entries = (await nextConfig.headers!()).filter(
    (e) => e.source === "/(.*)" && (e.has ?? []).every((h) => h.type === "host" && new RegExp(`^${h.value}$`).test(host)),
  );
  return entries.flatMap((e) => e.headers).filter((h) => h.key === "Content-Security-Policy").at(-1)!.value;
}

test("every page of the PekanClip host may load Turnstile, the portal may not", async () => {
  for (const host of ["clippers.pekangame.com", "clippers.localhost"]) {
    const csp = await policy(host);
    assert.match(csp, /script-src [^;]*https:\/\/challenges\.cloudflare\.com/, host);
    assert.match(csp, /frame-src https:\/\/challenges\.cloudflare\.com/, host);
  }
  assert.doesNotMatch(await policy("partner.pekangame.com"), /cloudflare/);
});
