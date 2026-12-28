import { indexableGames } from "./indexable-games.ts";
import { LEGAL_PAGE_PATHS } from "./page-meta.ts";
import { REGIONS, regionHref, type RegionCode } from "./region.ts";

/**
 * ADR-029 addendum decision 16 + ADR-140 decision 4. The sitemap's rows as a
 * pure function, so the rules are testable without a backend: static routes,
 * the pages that render only on some brands, then one row per indexable game.
 *
 * `lastModified` is sent only when it is a real date. The old code stamped
 * "now" on every static route and on any undated game, which Google learns to
 * ignore. A game's date is the one the catalog gives it (ADR-140 PR 2 moves it
 * to the content's publish date when there is one); a price change never
 * moves it, because prices change daily and that would be a lie again.
 */
export interface SitemapGame {
  slug: string;
  /** ISO date, or "" when the catalog has none. */
  addedAt: string;
  /** ADR-140 decision 4: when the game's content was last published (primary brand only). Wins over `addedAt`. */
  contentPublishedAt?: string | null;
  noIndex: boolean;
}

export interface SitemapInput {
  /** The serving brand's own canonical origin, no trailing slash (ADR-120). */
  origin: string;
  games: SitemapGame[];
  /** ADR-091: the reseller price list renders on this brand. */
  priceList: boolean;
  /** ADR-133 2026-12-28 addendum: /partnership renders on this brand. */
  partnership?: boolean;
  /** ADR-123: family slugs when the Game ID Checker is indexable here, else []. */
  checkIdSlugs: string[];
  /** ADR-126: /joki renders on this brand. */
  joki: boolean;
  /** ADR-140 2026-12-17 addendum (2), decision 5: /membership renders here (`capabilities.membership`). */
  membership?: boolean;
  /** The legal pages are indexed on the primary brand only (`legalPageRobots`). */
  legalPages: boolean;
  /** ADR-154 PR 7b addendum, point 9: the region these rows are for; the rest of the input is that region's. Default Malaysia. */
  region?: RegionCode;
}

export interface SitemapEntry {
  url: string;
  lastModified?: Date;
  /** hreflang → URL, when the same page exists in more than one region (decision 5). */
  alternates?: { languages: Record<string, string> };
}

export function buildSitemapEntries({ origin, games, priceList, partnership = false, checkIdSlugs, joki, membership = false, legalPages, region = "MY" }: SitemapInput): SitemapEntry[] {
  const url = (path: string) => origin + regionHref(path, region);
  const entries: SitemapEntry[] = [
    { url: origin + REGIONS[region].prefix },
    ...(legalPages ? LEGAL_PAGE_PATHS.map((path) => ({ url: url(path) })) : []),
    { url: url("/track-order") },
  ];

  if (priceList) entries.push({ url: url("/price-list") });

  if (partnership) entries.push({ url: url("/partnership") });

  if (checkIdSlugs.length > 0) {
    entries.push({ url: url("/check-id") });
    for (const slug of checkIdSlugs) entries.push({ url: url(`/check-id/${slug}`) });
  }

  if (joki) entries.push({ url: url("/joki") });

  if (membership) entries.push({ url: url("/membership") });

  for (const game of indexableGames(games)) {
    const date = game.contentPublishedAt || game.addedAt;
    entries.push({ url: url(`/order/${game.slug}`), ...(date ? { lastModified: new Date(date) } : {}) });
  }

  return entries;
}

/**
 * ADR-140 2026-12-17 addendum (2), decision 5: each region's rows, with the
 * hreflang alternates of every page that exists in more than one region. The
 * same rule as a page's own `<link rel="alternate">` (`hreflang()` in
 * lib/seo.ts): `x-default` is Malaysia's page, at the root.
 */
export function withHreflang(origin: string, perRegion: { region: RegionCode; entries: SitemapEntry[] }[]): SitemapEntry[] {
  const pathOf = (entry: SitemapEntry) => entry.url.slice(origin.length) || "/";
  const restOf = (path: string, region: RegionCode) => path.slice(REGIONS[region].prefix.length) || "/";

  const regionsByRest = new Map<string, RegionCode[]>();
  for (const { region, entries } of perRegion) {
    for (const entry of entries) {
      const rest = restOf(pathOf(entry), region);
      regionsByRest.set(rest, [...(regionsByRest.get(rest) ?? []), region]);
    }
  }

  return perRegion.flatMap(({ region, entries }) =>
    entries.map((entry) => {
      const rest = restOf(pathOf(entry), region);
      const regions = regionsByRest.get(rest) ?? [];
      if (regions.length < 2) return entry;

      const href = (r: RegionCode) => origin + (rest === "/" ? REGIONS[r].prefix || "" : regionHref(rest, r));
      const languages: Record<string, string> = { "x-default": regions.includes("MY") ? href("MY") : href(regions[0]) };
      for (const r of regions) languages[REGIONS[r].hreflang] = href(r);

      return { ...entry, alternates: { languages } };
    }),
  );
}
