import type { MetadataRoute } from "next";
import { headers } from "next/headers";
import { CLIPPERS_ORIGIN, isClippersHost } from "@/lib/clip/locale-path";
import { clipStatus } from "@/lib/clip/server-status";

/**
 * ADR-148 SEO/GEO addendum G7: one app, three hosts (portal, onboarding, clippers). Crawling is
 * never blocked here: a blocked page cannot show its `noindex`, and `noindex` (meta and header) is
 * what keeps the portal, onboarding and every non-public PekanClip page out of search. Only the
 * clippers host, after the launch (G3), names its sitemap.
 */
export default async function robots(): Promise<MetadataRoute.Robots> {
  const launched = isClippersHost((await headers()).get("host")) && (await clipStatus())?.launched === true;

  return { rules: { userAgent: "*", allow: "/" }, ...(launched ? { sitemap: `${CLIPPERS_ORIGIN}/sitemap.xml` } : {}) };
}
