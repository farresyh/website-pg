import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { join, relative } from "node:path";

/**
 * PRD §16 item 128: a list's first load is `<DataTable loading={…}>`
 * (skeleton rows from components/ui/datatable.tsx), not a "Loading…"
 * paragraph under the table. This fails when one comes back right after
 * a `</DataTable>`. Page-level loading (an early return, a Suspense
 * fallback, a modal waiting for its whole payload) is out of scope.
 *
 * ADR-104 2026-11-26 addendum: a list's `loading` comes from
 * `useListQuery` (stale-proof, dims rows on a refetch), either in the same
 * file or handed down as a component's own `loading` prop.
 */
const SRC = join(import.meta.dirname, "..");
// How far past `</DataTable>` the old sibling paragraph sat (its empty-state <p> came first).
const WINDOW = 600;

function sourceFiles(dir: string): string[] {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) return entry.name === "ui" ? [] : sourceFiles(path);
    return entry.name.endsWith(".tsx") ? [path] : [];
  });
}

test("no list renders its own Loading… text after a DataTable", () => {
  const offenders: string[] = [];
  for (const file of sourceFiles(SRC)) {
    const text = readFileSync(file, "utf8");
    let at = text.indexOf("</DataTable>");
    while (at !== -1) {
      const next = text.indexOf("<DataTable", at);
      const tail = text.slice(at, next === -1 ? at + WINDOW : Math.min(next, at + WINDOW));
      if (tail.includes("Loading…") || tail.includes("Loading...")) {
        offenders.push(`${relative(SRC, file)}:${text.slice(0, at).split("\n").length}`);
      }
      at = text.indexOf("</DataTable>", at + 1);
    }
  }
  assert.deepEqual(offenders, [], "use <DataTable loading={…}> instead of a Loading… paragraph");
});

test("every DataTable loading state comes from useListQuery", () => {
  const offenders: string[] = [];
  for (const file of sourceFiles(SRC)) {
    const text = readFileSync(file, "utf8");
    if (!/<DataTable\b[^>]*\bloading=\{/.test(text)) continue;
    const viaHook = text.includes("useListQuery(");
    const viaProp = /\bloading\??: boolean;/.test(text) && /<DataTable\b[^>]*\bloading=\{loading\}/.test(text);
    if (!viaHook && !viaProp) offenders.push(relative(SRC, file));
  }
  assert.deepEqual(offenders, [], "load the list through useListQuery and pass its `loading`");
});
