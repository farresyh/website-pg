import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { FONT_SIZE_TOKENS, cn } from "./utils.ts";

test("a size token survives a text colour after it", () => {
  assert.equal(cn("text-theme-sm text-ink"), "text-theme-sm text-ink");
  assert.equal(cn("block text-theme-xs", "text-ink-muted"), "block text-theme-xs text-ink-muted");
});

test("a later size still wins over an earlier one", () => {
  assert.equal(cn("text-theme-sm", "text-theme-xs"), "text-theme-xs");
  assert.equal(cn("text-sm", "text-page-title"), "text-page-title");
  assert.equal(cn("text-ink", "text-ink-muted"), "text-ink-muted");
});

test("every --text-* token in tokens.css is known to cn()", () => {
  const css = readFileSync(new URL("../app/tokens.css", import.meta.url), "utf8");
  const tokens = [...css.matchAll(/--text-([a-z0-9-]+):/g)].map((m) => m[1]).filter((t) => !t.endsWith("--line-height"));
  assert.deepEqual([...tokens].sort(), [...FONT_SIZE_TOKENS].sort());
});
