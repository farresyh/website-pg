import type { Currency } from "@/lib/money";

/**
 * ADR-154 2026-12-16 PR 7b addendum, point 1: the storefront's one region
 * module. `proxy.ts`, `apiFetch`, the links and SEO all read the prefix through
 * here. Mirrors the backend's `Region` (`path()`, `currency()`, `phoneCountry()`);
 * region.test.ts pins it.
 */
/** Every region, the backend's `Region` cases; the API's enums read this list. */
export const REGION_CODES = ["MY", "SG", "PH"] as const;

export type RegionCode = (typeof REGION_CODES)[number];

export const REGIONS: Record<RegionCode, { prefix: string; currency: Currency; phoneCountry: string; hreflang: string; label: string }> = {
  MY: { prefix: "", currency: "MYR", phoneCountry: "MY", hreflang: "en-MY", label: "Malaysia" },
  SG: { prefix: "/sg", currency: "SGD", phoneCountry: "SG", hreflang: "en-SG", label: "Singapore" },
  PH: { prefix: "/ph", currency: "PHP", phoneCountry: "PH", hreflang: "en-PH", label: "the Philippines" },
};

/** The request header `proxy.ts` sets; the backend reads it as `X-Storefront-Region`. */
export const REGION_HEADER = "x-storefront-region";

/**
 * Lower case only, and a whole segment: `/sgame` and `/phone` are not regions.
 * Built from `REGIONS` (ADR-140 2026-12-17 addendum (2), decision 10), so a new
 * region is one entry above.
 */
const PREFIX = new RegExp(
  `^/(${Object.values(REGIONS)
    .map((r) => r.prefix.slice(1))
    .filter(Boolean)
    .join("|")})(?=/|\\?|#|$)`,
);

/** Paths with one file per brand, at the root: never served under a prefix. */
const ROOT_ONLY = /^\/(api|_next|images)(\/|$)|^\/(sitemap\.xml|robots\.txt|llms\.txt|indexnow-key\.txt|favicon\.ico|icon|store-unavailable)$/;

/** Its own region (point 10 of the PR 7 addendum): links to it carry no prefix. */
const UNPREFIXED = /^\/order\/status(\/|$)/;

export function isRegionCode(value: unknown): value is RegionCode {
  return typeof value === "string" && value in REGIONS;
}

/** `/sg/order/mlbb` → `{ region: "SG", rest: "/order/mlbb" }`; an unprefixed path is Malaysia's. */
export function splitRegionPath(pathname: string): { region: RegionCode; rest: string } {
  const match = PREFIX.exec(pathname);
  if (!match) return { region: "MY", rest: pathname };

  const rest = pathname.slice(match[0].length);
  return { region: match[1].toUpperCase() as RegionCode, rest: rest.startsWith("/") ? rest : `/${rest}` };
}

/** A prefixed path that is no page: a 404 rather than a second sitemap or API under the prefix. */
export function isRootOnlyPath(rest: string): boolean {
  return ROOT_ONLY.test(rest);
}

/**
 * An internal path in `region`. External links, anchors, query-only links, an
 * already-prefixed path and the order status page pass through unchanged
 * (point 7). Admin-entered hrefs come through here too, via `Button`.
 */
export function regionHref(href: string, region: RegionCode): string {
  if (region === "MY" || !href.startsWith("/") || href.startsWith("//")) return href;
  if (PREFIX.test(href) || UNPREFIXED.test(href)) return href;

  const prefix = REGIONS[region].prefix;
  return href === "/" ? prefix : /^\/[?#]/.test(href) ? prefix + href.slice(1) : prefix + href;
}

/**
 * ADR-154 PR 7 addendum, point 17: the store to suggest to a visitor whose IP
 * country (`x-vercel-ip-country`) is another region the brand sells in, both
 * ways. Null when there is nothing to suggest. Never a redirect: the URL decides.
 */
export function suggestRegion(ipCountry: string | null, current: RegionCode, available: RegionCode[]): RegionCode | null {
  const target = (Object.keys(REGIONS) as RegionCode[]).find((code) => REGIONS[code].phoneCountry === ipCountry);
  return target && target !== current && available.includes(target) ? target : null;
}
