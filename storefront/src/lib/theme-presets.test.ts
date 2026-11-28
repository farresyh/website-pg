import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { DEFAULT_THEME_ID, THEMES, THEME_ROLES, affiliateThemes, getTheme, themeCss, themeFromLegacy } from "./theme-presets.ts";

// ADR-150 decision 5: every theme is complete, literal colours only.

test("every theme sets exactly the roles, each a hex colour", () => {
  for (const theme of Object.values(THEMES)) {
    assert.deepEqual(Object.keys(theme.colors), [...THEME_ROLES], `${theme.id}: roles`);
    for (const [role, value] of Object.entries(theme.colors)) {
      assert.match(value, /^#[0-9a-f]{6}([0-9a-f]{2})?$/, `${theme.id}.${role}`);
    }
    assert.ok(theme.mode === "light" || theme.mode === "dark", `${theme.id}: mode`);
  }
});

test("Digital Architect is the default and owned brands only", () => {
  assert.equal(getTheme(null).id, DEFAULT_THEME_ID);
  assert.equal(getTheme("nope").id, DEFAULT_THEME_ID);
  assert.ok(THEMES[DEFAULT_THEME_ID].ownedOnly);
  assert.ok(!affiliateThemes().some((theme) => theme.id === DEFAULT_THEME_ID));
});

test("the page's :root block carries every role", () => {
  const css = themeCss(THEMES.bumblebee);
  for (const role of THEME_ROLES) assert.ok(css.includes(`--color-${role}: ${THEMES.bumblebee.colors[role]};`), role);
});

test("the generated @theme is the default theme's roles", () => {
  const generated = readFileSync(join(import.meta.dirname, "../app/theme-roles.generated.css"), "utf8");
  const declared = [...generated.matchAll(/--color-([a-z-]+): ([^;]+);/g)].map(([, role, value]) => [role, value]);
  assert.deepEqual(declared, THEME_ROLES.map((role) => [role, THEMES[DEFAULT_THEME_ID].colors[role]]));
  const globals = readFileSync(join(import.meta.dirname, "../app/globals.css"), "utf8");
  assert.doesNotMatch(globals, /--color-[a-z-]+\s*:/, "colour values live only in theme-presets.ts");
});

test("the old preset + mode pair maps to its theme (expand, then contract)", () => {
  assert.equal(themeFromLegacy("bumblebee", "dark"), "bumblebee-dark");
  assert.equal(themeFromLegacy("bumblebee", "light"), "bumblebee");
  assert.equal(themeFromLegacy("emerald", "dark"), "emerald");
  assert.equal(themeFromLegacy("default", null), DEFAULT_THEME_ID);
  assert.equal(themeFromLegacy(null, null), DEFAULT_THEME_ID);
  assert.equal(themeFromLegacy("ocean", "light"), DEFAULT_THEME_ID);
});
