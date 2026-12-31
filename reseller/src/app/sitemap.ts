import type { MetadataRoute } from "next";
import { headers } from "next/headers";
import { CLIP_LOCALES, CLIPPERS_ORIGIN, PUBLIC_PAGES, isClippersHost, localizedPath } from "@/lib/clip/locale-path";
import { publicCampaigns } from "@/lib/clip/server-campaigns";
import { isSearchable } from "@/lib/clip/seo";
import { clipStatus } from "@/lib/clip/server-status";

/**
 * ADR-148 SEO/GEO addendum G4, G7: after the launch, the clippers host lists its public pages in
 * every language, each with its alternates. Empty before the launch and on the other hosts. An
 * error when the campaigns cannot be read: a search engine keeps the last one it read.
 */
export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  if (!isClippersHost((await headers()).get("host")) || !isSearchable(await clipStatus())) return [];

  const campaigns = (await publicCampaigns()).map((c) => `/campaigns/${c.id}` as const);

  return [...PUBLIC_PAGES, ...campaigns].flatMap((page) => {
    const legal = page === "/terms" || page === "/privacy";
    const languages = Object.fromEntries(CLIP_LOCALES.map((l) => [l, `${CLIPPERS_ORIGIN}${localizedPath(l, page)}`]));
    return CLIP_LOCALES.map((locale) => ({
      url: `${CLIPPERS_ORIGIN}${localizedPath(locale, page)}`,
      changeFrequency: legal ? ("monthly" as const) : ("weekly" as const),
      priority: page === "/" ? 1 : legal ? 0.3 : 0.8,
      alternates: { languages },
    }));
  });
}
