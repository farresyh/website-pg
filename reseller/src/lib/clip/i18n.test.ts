import { test } from "node:test";
import assert from "node:assert/strict";
import { DICTIONARIES, isLocale, LOCALES } from "./i18n.ts";

/** Every key path of a dictionary, arrays included by index. */
function paths(value: unknown, prefix = ""): string[] {
  if (Array.isArray(value)) return value.flatMap((v, i) => paths(v, `${prefix}[${i}]`));
  if (value !== null && typeof value === "object") return Object.entries(value).flatMap(([k, v]) => paths(v, prefix ? `${prefix}.${k}` : k));
  return [prefix];
}

test("every language has exactly the English keys, none of them empty", () => {
  const english = paths(DICTIONARIES.en).sort();
  for (const locale of LOCALES) {
    assert.deepEqual(paths(DICTIONARIES[locale]).sort(), english, locale);
    for (const p of paths(DICTIONARIES[locale])) {
      const value = p.split(/\.|\[|\]/).filter(Boolean).reduce<unknown>((o, k) => (o as Record<string, unknown>)[k], DICTIONARIES[locale]);
      assert.ok(typeof value === "string" && value.trim() !== "", `${locale}: ${p} is empty`);
    }
  }
});

test("only the three PekanClip languages are locales", () => {
  assert.ok(isLocale("ms") && isLocale("id") && isLocale("en"));
  assert.ok(!isLocale("fr") && !isLocale(undefined) && !isLocale(""));
});

test("fill puts values into placeholders and leaves unknown ones visible", async () => {
  const { fill } = await import("./i18n.ts");
  assert.equal(fill("day {n} of {total}", { n: 3, total: 30 }), "day 3 of 30");
  assert.equal(fill("Hi {name}", {}), "Hi {name}");
});
