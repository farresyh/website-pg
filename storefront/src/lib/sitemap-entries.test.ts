import { test } from "node:test";
import assert from "node:assert/strict";
import { buildSitemapEntries, withHreflang } from "./sitemap-entries.ts";
import { indexableGames } from "./indexable-games.ts";

// ADR-140 decision 4: an honest sitemap. A page's `lastmod` is only sent when
// it is a real date; "now" on every request teaches Google to ignore it.

const ORIGIN = "https://pekangame.com";
const base = { origin: ORIGIN, games: [], priceList: false, checkIdSlugs: [], joki: false, legalPages: true };

test("static pages carry no lastmod", () => {
  const entries = buildSitemapEntries(base);
  assert.deepEqual(
    entries.map((e) => e.url),
    [ORIGIN, `${ORIGIN}/terms`, `${ORIGIN}/privacy`, `${ORIGIN}/about-us`, `${ORIGIN}/refund-policy`, `${ORIGIN}/track-order`],
  );
  assert.ok(entries.every((e) => e.lastModified === undefined));
});

test("a game's lastmod is its real date, and absent when it has none", () => {
  const entries = buildSitemapEntries({
    ...base,
    games: [
      { slug: "valorant", addedAt: "2026-09-29T14:22:10.000Z", noIndex: false },
      { slug: "undated", addedAt: "", noIndex: false },
    ],
  });
  const valorant = entries.find((e) => e.url.endsWith("/order/valorant"));
  const undated = entries.find((e) => e.url.endsWith("/order/undated"));
  assert.equal(valorant?.lastModified?.toISOString(), "2026-09-29T14:22:10.000Z");
  assert.equal(undated?.lastModified, undefined);
});

test("a published content date is the game's lastmod, ahead of its creation date", () => {
  const entries = buildSitemapEntries({
    ...base,
    games: [{ slug: "valorant", addedAt: "2026-09-29T14:22:10.000Z", contentPublishedAt: "2026-11-20T03:00:00.000Z", noIndex: false }],
  });
  assert.equal(entries.find((e) => e.url.endsWith("/order/valorant"))?.lastModified?.toISOString(), "2026-11-20T03:00:00.000Z");
});

test("a noindex game is left out", () => {
  const urls = buildSitemapEntries({
    ...base,
    games: [
      { slug: "listed", addedAt: "", noIndex: false },
      { slug: "hidden", addedAt: "", noIndex: true },
    ],
  }).map((e) => e.url);
  assert.ok(urls.includes(`${ORIGIN}/order/listed`));
  assert.ok(!urls.includes(`${ORIGIN}/order/hidden`));
});

test("optional pages appear only where they render", () => {
  const off = buildSitemapEntries(base).map((e) => e.url);
  for (const path of ["/price-list", "/partnership", "/check-id", "/joki"]) assert.ok(!off.includes(`${ORIGIN}${path}`), path);

  const on = buildSitemapEntries({ ...base, priceList: true, partnership: true, checkIdSlugs: ["mobile-legends"], joki: true }).map((e) => e.url);
  for (const path of ["/price-list", "/partnership", "/check-id", "/check-id/mobile-legends", "/joki"]) assert.ok(on.includes(`${ORIGIN}${path}`), path);
});

test("the shared filter drops only noindex games and keeps order", () => {
  const games = [
    { slug: "a", noIndex: false },
    { slug: "b", noIndex: true },
    { slug: "c", noIndex: false },
  ];
  assert.deepEqual(indexableGames(games).map((g) => g.slug), ["a", "c"]);
});

// The shared legal text names the operating company, so another brand's
// sitemap leaves those pages out (they are noindex there too).
test("another brand's sitemap leaves out the legal pages", () => {
  const entries = buildSitemapEntries({ ...base, origin: "https://ohahastore.com", legalPages: false });
  assert.deepEqual(
    entries.map((e) => e.url),
    ["https://ohahastore.com", "https://ohahastore.com/track-order"],
  );
});

test("a region's rows carry its prefix (ADR-154 PR 7b, point 9)", () => {
  const rows = buildSitemapEntries({ origin: "https://pekangame.com", games: [{ slug: "mlbb", addedAt: "", noIndex: false }], priceList: false, checkIdSlugs: [], joki: false, legalPages: false, region: "SG" });
  assert.deepEqual(rows.map((r) => r.url), ["https://pekangame.com/sg", "https://pekangame.com/sg/track-order", "https://pekangame.com/sg/order/mlbb"]);
});

// ADR-140 2026-12-17 addendum (2), decision 5.
test("membership is listed only where the brand offers it", () => {
  assert.equal(buildSitemapEntries(base).some((e) => e.url.endsWith("/membership")), false);
  assert.equal(buildSitemapEntries({ ...base, membership: true }).some((e) => e.url === `${ORIGIN}/membership`), true);
});

test("a page in several regions names each, a region-only page names none", () => {
  const games = (slugs: string[]) => slugs.map((slug) => ({ slug, addedAt: "", noIndex: false }));
  const entries = withHreflang(ORIGIN, [
    { region: "MY", entries: buildSitemapEntries({ ...base, games: games(["pubg-mobile-global", "free-fire-malaysia"]) }) },
    { region: "SG", entries: buildSitemapEntries({ ...base, region: "SG", legalPages: false, games: games(["pubg-mobile-global", "free-fire-singapore"]) }) },
  ]);

  const pubgSg = entries.find((e) => e.url === `${ORIGIN}/sg/order/pubg-mobile-global`);
  assert.deepEqual(pubgSg?.alternates?.languages, {
    "x-default": `${ORIGIN}/order/pubg-mobile-global`,
    "en-MY": `${ORIGIN}/order/pubg-mobile-global`,
    "en-SG": `${ORIGIN}/sg/order/pubg-mobile-global`,
  });
  assert.deepEqual(entries.find((e) => e.url === ORIGIN)?.alternates?.languages, { "x-default": ORIGIN, "en-MY": ORIGIN, "en-SG": `${ORIGIN}/sg` });
  assert.equal(entries.find((e) => e.url.endsWith("/free-fire-malaysia"))?.alternates, undefined);
  assert.equal(entries.find((e) => e.url.endsWith("/terms"))?.alternates, undefined);
});
