import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { join } from "node:path";
import { THEME_ROLES } from "./theme-presets.ts";

/**
 * ADR-150 decision 8 (as the admin's and the portal's color-tokens tests):
 * Tailwind v4 silently drops a colour class whose `--color-*` role doesn't
 * exist, so a mistyped or removed role shows no colour and no error. This
 * fails on any colour-prefixed class that is neither a theme role, a
 * Tailwind palette colour, nor a non-colour utility of the same prefix.
 */
const SRC = join(import.meta.dirname, "..");
const ROLES = new Set<string>(THEME_ROLES);
const PALETTES = /^(slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-\d{2,3}$/;
const globals = readFileSync(join(SRC, "app/globals.css"), "utf8");
const TEXT_SIZES = [...globals.matchAll(/--text-([a-z-]+?):/g)].map(([, name]) => name);
const NON_COLOUR = new Set([
  "white", "black", "transparent", "current", "inherit", "none",
  // text
  "xs", "sm", "base", "lg", "xl", "2xl", "3xl", "4xl", "5xl", "left", "center", "right", "justify", "start", "end", "wrap", "nowrap", "balance", "pretty", "ellipsis", "clip", ...TEXT_SIZES,
  // border / divide / outline
  "t", "b", "l", "r", "x", "y", "s", "e", "collapse", "separate", "solid", "dashed", "dotted", "double", "hidden",
  // bg
  "gradient-to-t", "gradient-to-b", "gradient-to-l", "gradient-to-r", "cover", "contain", "fixed", "local", "scroll", "no-repeat", "repeat",
  // shadow
  "inner",
]);

function sourceFiles(dir: string): string[] {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) return sourceFiles(path);
    return /\.tsx?$/.test(entry.name) && !entry.name.endsWith(".test.ts") && entry.name !== "theme-presets.ts" ? [path] : [];
  });
}

const UTILITY = /(?<![\w-])(?:[\w[\]():&-]+:)*(?:bg|text|border(?:-[trblxyse])?|ring|outline|fill|stroke|from|via|to|divide|decoration|placeholder|caret|accent|shadow)-([a-z][a-z0-9-]*?)(?:-\d+)?(?:\/\d+)?(?![\w-])/g;

test("every colour class names a theme role", () => {
  const unknown = new Map<string, string>();
  for (const file of sourceFiles(SRC)) {
    const code = readFileSync(file, "utf8").replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, "");
    for (const [match, name] of code.matchAll(UTILITY)) {
      const full = match.replace(/^.*:/, "").replace(/\/\d+$/, "").replace(/^[a-z]+(?:-[trblxyse])?-/, "");
      if (ROLES.has(name) || ROLES.has(full) || NON_COLOUR.has(name) || NON_COLOUR.has(full) || PALETTES.test(full) || /^offset(-\d+)?$/.test(full)) continue;
      unknown.set(match, file.slice(SRC.length + 1));
    }
  }
  assert.deepEqual([...unknown].map(([cls, file]) => `${cls} (${file})`), [], "Use a role from lib/theme-presets.ts THEME_ROLES.");
});

test("no dark: colour overrides: a theme sets its colours on :root", () => {
  const hits = sourceFiles(SRC).flatMap((file) =>
    [...readFileSync(file, "utf8").matchAll(/(?<![\w-])dark:(?:text|bg|border|ring|outline|fill|stroke|divide|placeholder)-[\w/[\].-]+/g)].map((m) => `${m[0]} (${file.slice(SRC.length + 1)})`),
  );
  assert.deepEqual(hits, []);
});
