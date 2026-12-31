import type { Metadata } from "next";
import type { ClipSiteStatus } from "@/lib/clip/api";
import { CLIP_BRAND } from "@/lib/clip/brand";
import { CLIP_LOCALES, CLIPPERS_ORIGIN, localizedPath, type ClipLocale, type PublicPage } from "@/lib/clip/locale-path";

const OG_LOCALE: Record<ClipLocale, string> = { ms: "ms_MY", id: "id_ID", en: "en_MY" };

/**
 * G3, revised 2026-12-31 (E3): hidden only while the API says PekanClip has not launched. The launch
 * is never undone, so an API that does not answer must not put `noindex` on every page.
 */
export const isSearchable = (status: ClipSiteStatus | null): boolean => status?.launched !== false;

/**
 * ADR-148 SEO/GEO addendum: a public page's metadata. Its canonical URL and the `hreflang`
 * alternates of the same page in the other languages (G2, `x-default` the Malay page), the
 * share card drawn by `/api/clip-og` (G6), and `index` only once PekanClip has launched (G3).
 */
export function clipPageMetadata(input: { locale: ClipLocale; page: PublicPage; status: ClipSiteStatus | null; title: string; description: string; cover?: string | null }): Metadata {
  const { locale, page, status, title, description } = input;
  const canonical = localizedPath(locale, page);
  const languages: Record<string, string> = Object.fromEntries(CLIP_LOCALES.map((l) => [l, localizedPath(l, page)]));
  languages["x-default"] = localizedPath("ms", page);
  // P2: a campaign shares its own cover; without one, the site card.
  const image = input.cover ? { url: input.cover, alt: title } : { url: `/api/clip-og?lang=${locale}`, width: 1200, height: 630, alt: title };
  const searchable = isSearchable(status);

  return {
    metadataBase: new URL(CLIPPERS_ORIGIN),
    title,
    description,
    alternates: { canonical, languages },
    openGraph: { type: "website", siteName: CLIP_BRAND.name, locale: OG_LOCALE[locale], url: canonical, title, description, images: [image] },
    twitter: { card: "summary_large_image", title, description, images: [image.url] },
    robots: { index: searchable, follow: searchable },
  };
}
