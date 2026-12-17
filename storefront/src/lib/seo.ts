import type { Metadata, ResolvingMetadata } from "next";
import { z } from "zod";
import { apiFetch, requestRegion } from "@/lib/api-client";
import { getBranding } from "@/lib/branding";
import { REGIONS, regionHref, type RegionCode } from "@/lib/region";
import { parseResponse } from "@/lib/schema-validation";
import { catalogCache, safeRead } from "@/lib/cache";
import { TRACKING_ID_PATTERN } from "@/lib/tracking/vendors";

/**
 * ADR-029 — public SEO data consumed server-side: settings/templates/
 * pixel IDs for generateMetadata()/layout, redirects for proxy.ts's
 * in-memory cache (decision 9 — Next.js 16 renamed middleware.ts to
 * proxy.ts, confirmed against this project's own bundled docs per
 * storefront/AGENTS.md), crawler rules for app/robots.ts.
 * `getSeoScripts` (addendum 2 decision 13's admin-authored free-text
 * <script> feed) removed by ADR-101 decision 9.
 *
 * ADR-044: schemas are the source of truth for the wire shapes below.
 */

/** ADR-151 decision 4: an ID failing the shared rule is dropped (null), never loaded. */
const TrackingIdSchema = z
  .string()
  .nullable()
  .transform((id) => (id !== null && TRACKING_ID_PATTERN.test(id) ? id : null));

const SeoSettingsSchema = z.object({
  default_meta_title: z.string().nullable(),
  default_meta_description: z.string().nullable(),
  default_og_image: z.string().nullable(),
  meta_title_template: z.string().nullable(),
  meta_description_template: z.string().nullable(),
  ga_measurement_id: TrackingIdSchema,
  fb_pixel_id: TrackingIdSchema,
  tiktok_pixel_id: TrackingIdSchema,
  /** ADR-151 decision 9: the server owns GA4 purchase; optional for deploy skew. */
  ga4_server_purchase: z.boolean().optional().default(false),
  /** ADR-151 decision 15: sent only for an owned brand; optional for deploy skew. */
  clarity_project_id: TrackingIdSchema.optional().default(null),
  schema_organization_enabled: z.boolean(),
  schema_product_enabled: z.boolean(),
  schema_breadcrumb_enabled: z.boolean(),
});

export type SeoSettings = z.infer<typeof SeoSettingsSchema>;

const CrawlerRuleWireSchema = z.object({
  bot_name: z.string(),
  user_agent: z.string(),
  is_allowed: z.boolean(),
  crawl_delay: z.number().nullable(),
  disallow_paths: z.array(z.string()).nullable(),
});

export type CrawlerRuleWire = z.infer<typeof CrawlerRuleWireSchema>;

const SEO_SETTINGS_FALLBACK: SeoSettings = {
  default_meta_title: null,
  default_meta_description: null,
  default_og_image: null,
  meta_title_template: null,
  meta_description_template: null,
  ga_measurement_id: null,
  fb_pixel_id: null,
  tiktok_pixel_id: null,
  ga4_server_purchase: false,
  clarity_project_id: null,
  schema_organization_enabled: false,
  schema_product_enabled: false,
  schema_breadcrumb_enabled: false,
};

/**
 * ADR-071 PR1: `getSeoSettings` feeds the root layout,
 * which no longer carries `force-dynamic` (so `loading.tsx` and RSC
 * prefetch work). They join the shared `catalog` Data-Cache tag — an
 * admin SEO save purges it via the PR2 revalidation webhook (mirroring
 * Laravel's own `forgetCache()`), with the 60s TTL as the interim
 * freshness floor until that lands.
 *
 * `getCrawlerRules` stays uncached: `app/robots.ts` keeps
 * `force-dynamic` (route handler, per ADR-071), and a stale
 * `/robots.txt` was a real past incident — an admin-added crawler rule
 * took up to a minute to appear.
 */
export async function getSeoSettings(): Promise<SeoSettings> {
  const path = "/api/catalog/seo/settings";
  return safeRead(
    "getSeoSettings",
    async () => {
      const raw = await apiFetch<unknown>(path, { next: catalogCache });
      return parseResponse(SeoSettingsSchema, raw, "SeoSettings", path);
    },
    SEO_SETTINGS_FALLBACK,
  );
}

export async function getCrawlerRules(): Promise<CrawlerRuleWire[]> {
  const path = "/api/catalog/seo/robots";
  return safeRead(
    "getCrawlerRules",
    async () => {
      const raw = await apiFetch<unknown>(path, { cache: "no-store" });
      return parseResponse(z.array(CrawlerRuleWireSchema), raw, "CrawlerRuleWire[]", path);
    },
    [],
  );
}

/**
 * ADR-120 decision 3: a page's canonical + og:url, as paths that the
 * root layout's `metadataBase` (the brand's canonical origin) resolves.
 * Setting `openGraph` on a page replaces the parent's whole object
 * (Next metadata merging), so the inherited OG image is carried over
 * unless the page passes its own.
 *
 * ADR-154 2026-12-16 PR 7 addendum, point 13: the canonical is the page in
 * its own region, with `hreflang` for each region the page exists in
 * (`availableIn`, default every region the brand sells in; a Malaysia-only
 * page passes `["MY"]`). A page shown where it is not sold ("Malaysia only")
 * points at its Malaysian page.
 */
export async function canonicalMetadata(
  path: string,
  parent: ResolvingMetadata,
  ogImage?: string | null,
  availableIn?: RegionCode[],
): Promise<Pick<Metadata, "alternates" | "openGraph">> {
  const [inherited, region, branding] = await Promise.all([parent, requestRegion(), getBranding()]);
  const inheritedImages = inherited.openGraph?.images ?? [];
  const regions = (availableIn ?? branding.regions).filter((r) => branding.regions.includes(r));
  const canonical = regionHref(path, regions.includes(region) ? region : "MY");

  return {
    alternates: { canonical, ...(regions.length > 1 ? { languages: hreflang(path, regions) } : {}) },
    // ADR-140 2026-12-17 addendum (2), decision 5: the page's region and brand.
    openGraph: {
      url: canonical,
      images: ogImage ? [{ url: ogImage }] : inheritedImages,
      type: "website",
      siteName: branding.storeName,
      locale: REGIONS[regions.includes(region) ? region : "MY"].hreflang.replace("-", "_"),
    },
  };
}

/** `en-MY` and `x-default` at the root, then each other region at its prefix. */
export function hreflang(path: string, regions: RegionCode[]): Record<string, string> {
  return Object.fromEntries([
    ["x-default", path],
    ...regions.map((r) => [REGIONS[r].hreflang, regionHref(path, r)]),
  ]);
}

/**
 * Wave 3 S-1: JSON.stringify alone doesn't escape `<`, so an
 * affiliate-controlled `store_name` of `</script><script>…` breaks out
 * of an inline `<script type="application/ld+json">`. The unicode
 * escape is still valid JSON, so crawlers read the same value.
 */
export function jsonLdHtml(data: unknown): string {
  return JSON.stringify(data).replace(/</g, "\\u003c");
}
