import type { MetadataRoute } from "next";
import { listGames } from "@/lib/catalog";
import { getBranding } from "@/lib/branding";
import { listPlayerCheckFamilies } from "@/lib/player-check";
import { buildSitemapEntries } from "@/lib/sitemap-entries";

/**
 * Forces this to fetch at request time rather than build time — a
 * game added/removed between deploys should show up without a
 * rebuild, and this also avoids requiring the backend to be reachable
 * during `next build` (which a static/cached sitemap would need).
 */
export const dynamic = "force-dynamic";

/**
 * ADR-029 addendum decision 16 — fully automatic, no admin-configurable
 * priority/changefreq (deliberately rejected as a vanity control with
 * no real SEO effect). Static routes plus one entry per game's
 * /order/[slug] page. ADR-120 decision 1: every URL is on the serving
 * brand's own canonical origin, never the platform's.
 */
export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const [branding, games, playerCheck] = await Promise.all([getBranding(), listGames(), listPlayerCheckFamilies()]);
  const { capabilities } = branding;

  // The rows and their rules (honest lastmod, noindex games out) live in
  // lib/sitemap-entries.ts, where they are tested (ADR-140 decision 4).
  return buildSitemapEntries({
    origin: branding.canonicalOrigin,
    games,
    // ADR-140 2026-11-22 addendum (2): a page is listed only where the brand offers it.
    priceList: capabilities.priceList,
    // ADR-123 decision 10: the Game ID Checker is listed on the primary brand only.
    checkIdSlugs: capabilities.checkId && playerCheck.indexable ? playerCheck.families.map((family) => family.slug) : [],
    joki: capabilities.joki,
    // The shared legal text names the operating company: indexed on the primary brand only.
    legalPages: branding.isPrimary,
  });
}
