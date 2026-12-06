import type { MetadataRoute } from "next";
import { headers } from "next/headers";
import { CLIP_LOCALES, CLIPPERS_ORIGIN, PUBLIC_PAGES, isClippersHost, localizedPath } from "@/lib/clip/locale-path";
import { clipStatus } from "@/lib/clip/server-status";

/**
 * ADR-148 SEO/GEO addendum G4, G7: after the launch, the clippers host lists its public pages in
 * every language, each with its alternates. Empty before the launch and on the other hosts.
 */
export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  if (!isClippersHost((await headers()).get("host")) || (await clipStatus())?.launched !== true) return [];

  return PUBLIC_PAGES.flatMap((page) => {
    const languages = Object.fromEntries(CLIP_LOCALES.map((l) => [l, `${CLIPPERS_ORIGIN}${localizedPath(l, page)}`]));
    return CLIP_LOCALES.map((locale) => ({
      url: `${CLIPPERS_ORIGIN}${localizedPath(locale, page)}`,
      changeFrequency: page === "/" ? ("weekly" as const) : ("monthly" as const),
      priority: page === "/" ? 1 : 0.3,
      alternates: { languages },
    }));
  });
}
