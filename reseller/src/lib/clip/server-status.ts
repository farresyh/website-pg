import type { ClipSiteStatus } from "@/lib/clip/api";

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

/**
 * ADR-148 SEO/GEO addendum G5: `/api/clipper/status` read on the server, for the pages, their
 * metadata, robots, the sitemap, `llms.txt` and the share image. Cached for 5 minutes and served
 * stale while it refreshes: Laravel limits `/status` per IP, and every server render comes from
 * Vercel's few IPs, so an uncached fetch per page view would be refused under traffic (the
 * finding PR B fixed for sign-in). Null when the API cannot answer: callers leave the figures out
 * rather than show `{min}`.
 */
export async function clipStatus(): Promise<ClipSiteStatus | null> {
  try {
    const response = await fetch(`${API_BASE_URL}/api/clipper/status`, {
      headers: { Accept: "application/json" },
      next: { revalidate: 300 },
    });
    return response.ok ? ((await response.json()) as ClipSiteStatus) : null;
  } catch {
    return null;
  }
}
