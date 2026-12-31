import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { PAGE_META_KEYS, legalPageRobots, pageMeta } from "./page-meta.ts";

// ADR-140 decisions 1–2: one registry gives every static page its own title
// and description, in the words Malaysians type, with no claim the data
// can't back. The bug this replaces: four pages shared one hardcoded
// description ("... Delivered in 3 minutes.") because they had none.

// ADR-154 PR 7b-3: every rule holds for Malaysia's set and the English one abroad.
const rendered = (["MY", "SG", "PH"] as const).flatMap((region) =>
  PAGE_META_KEYS.map((key) => ({ key: `${region} ${key}`, region, ...pageMeta(key, "PekanGame", region) })),
);

test("no two pages share a title or a description", () => {
  for (const region of ["MY", "SG"] as const) {
    for (const field of ["title", "description"] as const) {
      const values = rendered.filter((page) => page.region === region).map((page) => page[field]);
      assert.equal(new Set(values).size, values.length, `a ${region} ${field} is used by two pages`);
    }
  }
});

// ADR-140 2027-01-01 addendum: a page with no description of its own inherits the
// root layout's, which is the home page's. Membership did, in Malaysia and the Philippines.
test("every page sets its own description, or is not indexed", () => {
  const app = new URL("../app/", import.meta.url);
  const pages = readdirSync(app, { recursive: true, encoding: "utf8" }).filter((path) => path.endsWith("page.tsx"));
  assert.ok(pages.length > 10);
  for (const path of pages) {
    const source = readFileSync(new URL(path, app), "utf8");
    assert.match(source, /pageMeta\(|\bdescription\b|robots: \{ index: false/, `${path} would show the home page's description`);
  }
});

test("a title and a description stay inside what Google shows", () => {
  for (const { key, title, description } of rendered) {
    assert.ok(title.length <= 60, `${key} title is ${title.length} characters`);
    assert.ok(description.length >= 70 && description.length <= 160, `${key} description is ${description.length} characters`);
  }
});

test("the store name is in every title and no token is left over", () => {
  for (const { key, title, description } of rendered) {
    assert.ok(title.includes("PekanGame"), `${key} title lacks the store name`);
    assert.doesNotMatch(`${title} ${description}`, /[{}]/, `${key} has an unreplaced token`);
  }
});

test("an affiliate's pages carry its own name, never the platform's", () => {
  for (const key of PAGE_META_KEYS) {
    const { title, description } = pageMeta(key, "Acme Resell", "MY");
    assert.ok(title.includes("Acme Resell"), `${key} title`);
    assert.doesNotMatch(`${title} ${description}`, /PekanGame/, `${key} leaks the platform name`);
  }
});

test("no page states a delivery time", () => {
  for (const { key, title, description } of rendered) {
    assert.doesNotMatch(`${title} ${description}`, /\b\d+\s*(minit|minute|min|saat|second|jam|hour)/i, `${key} claims a time`);
  }
});

test("the store name is substituted as plain text", () => {
  const { title } = pageMeta("about-us", "A {store_name} B", "MY");
  assert.ok(title.includes("A {store_name} B"));
});

test("legal pages are noindex on every brand but the primary", () => {
  assert.deepEqual(legalPageRobots(true), {});
  assert.deepEqual(legalPageRobots(false), { robots: { index: false, follow: true } });
});

test("abroad no page reads Malay or names Malaysia (ADR-154 PR 7b-3)", () => {
  for (const { key, region, title, description } of rendered.filter((page) => page.region !== "MY")) {
    assert.doesNotMatch(`${title} ${description}`, /Malaysia|Murah|Tanpa|Terma|Dasar|Semak|Kedai|Tentang|Kenali|bayar/i, key);
    if (key.endsWith(" home")) assert.ok(title.includes(region === "SG" ? "Singapore" : "the Philippines"), key);
  }
});

test("tokens render in one pass: a store name holding a token is left as typed", () => {
  assert.equal(pageMeta("home", "A {country} B", "SG").title, "A {country} B - Game Top Up in Singapore");
});
