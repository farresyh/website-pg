import { apiFetch } from "@/lib/api-client";

/**
 * ADR-140 2026-12-17 addendum (2), decision 8: the IndexNow key file, which
 * proves to Bing and the other IndexNow engines that this site sent the
 * submission. The backend answers for the primary brand only, and only when a
 * key is configured; anything else is a 404.
 */
export const dynamic = "force-dynamic";

export async function GET() {
  try {
    const { key } = await apiFetch<{ key: string }>("/api/catalog/seo/indexnow-key", { cache: "no-store" });
    if (typeof key === "string" && /^[A-Za-z0-9-]{8,128}$/.test(key)) {
      return new Response(key, { headers: { "Content-Type": "text/plain; charset=utf-8" } });
    }
  } catch {
    // Not the primary, no key, or the backend is down: no key file.
  }

  return new Response("Not found", { status: 404 });
}
