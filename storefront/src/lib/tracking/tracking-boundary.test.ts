import { test } from "node:test";
import assert from "node:assert/strict";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";

// ADR-151 decision 2: only lib/tracking talks to a vendor global. A
// component calling gtag/fbq/ttq directly would bypass the payload rule,
// the once-per-visit guards and the purchase marker.

const SRC = join(import.meta.dirname, "..", "..");
const VENDOR_CALL = /\b(gtag|fbq|clarity)\s*\(|\bttq\s*\.|\bdataLayer\b|window\.clarity\b/;

function files(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) return files(path);
    return /\.(ts|tsx)$/.test(name) ? [path] : [];
  });
}

test("no file outside lib/tracking calls a vendor global", () => {
  const offenders = files(SRC)
    .map((path) => relative(SRC, path))
    .filter((rel) => !rel.startsWith(join("lib", "tracking")))
    .filter((rel) => VENDOR_CALL.test(readFileSync(join(SRC, rel), "utf8")));
  assert.deepEqual(offenders, []);
});
