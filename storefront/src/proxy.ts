import { NextResponse } from "next/server";
import type { NextFetchEvent, NextRequest } from "next/server";
import { createStaleCache } from "@/lib/stale-cache";
import { REGION_HEADER, isRootOnlyPath, regionHref, splitRegionPath, type RegionCode } from "@/lib/region";

/**
 * ADR-029 decision 3/9 — redirect execution. Next.js 16 deprecated and
 * renamed the `middleware.ts` file convention to `proxy.ts` (confirmed
 * against this project's own bundled docs, per storefront/AGENTS.md's
 * warning not to assume conventions from training data) — this file
 * (not middleware.ts) is where that lookup lives. Proxy defaults to
 * the Node.js runtime in this version, so this module-level cache
 * persists across requests within one server process.
 */

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

/**
 * ADR-078 2026-11-08 addendum: this file runs before every page, so nothing
 * here may make a visitor wait for the API once it holds an answer. A redirect
 * or a host verdict older than 15s is served while a new one loads behind it.
 *
 * The 15s stays because there is no cross-instance invalidation for this
 * module cache (ADR-078 decision 2). Next's Data Cache can't help: fetch cache
 * options have no effect in Proxy.
 */
const FRESH_MS = 15_000;

/** After a quiet hour the old answer isn't trusted, and one reader waits. */
const STALE_LIMIT_MS = 3_600_000;

/** Only an empty cache waits on this; past it the page is served, as on any failed read. */
const API_TIMEOUT_MS = 2_000;

/**
 * ADR-078 decision 2 — the primary storefront hostname(s). A request on
 * one of these is a known host with no backend round-trip: only a
 * third-party custom domain (ADR-060) needs `/api/catalog/storefront-status`.
 * Comma-separated, lower-case, no scheme; must stay in sync with the
 * backend's `STOREFRONT_PRIMARY_HOSTS`.
 */
const PRIMARY_HOSTS = new Set(
  (process.env.NEXT_PUBLIC_PRIMARY_HOSTS ?? "")
    .split(",")
    .map((h) => h.trim().toLowerCase())
    .filter(Boolean),
);

interface RedirectRule {
  from_path: string;
  to_path: string;
  status_code: 301 | 302;
}

type Background = (work: Promise<unknown>) => void;

const redirectRules = createStaleCache<Map<string, RedirectRule>>({ freshMs: FRESH_MS, staleLimitMs: STALE_LIMIT_MS });

/**
 * ADR-060 PR-5 — a custom domain that is not attached to any active
 * affiliate (never verified, suspended, removed) must show a hard "store
 * unavailable" page, never the fallback storefront. `ResolveStorefrontBrand`
 * on the backend answers `/api/catalog/storefront-status` with a coded
 * 404 for such a host; this caches that verdict per host. The backend still
 * refuses such a host on every API call, so a stale verdict shows at most a
 * page that can't sell.
 *
 * ADR-154 2026-12-16 PR 7b addendum, point 5: the same call answers whether the
 * brand sells in a prefixed region (a coded `unknown_storefront_region`), so the
 * verdict is per host and region.
 */
type Verdict = "ok" | "unknown_host" | "unknown_region";

const verdicts = createStaleCache<Verdict>({ freshMs: FRESH_MS, staleLimitMs: STALE_LIMIT_MS });

async function loadVerdict(host: string, region: RegionCode): Promise<Verdict> {
  try {
    const res = await fetch(`${API_BASE_URL}/api/catalog/storefront-status`, {
      headers: { Accept: "application/json", "X-Storefront-Host": host, "X-Storefront-Region": region },
      signal: AbortSignal.timeout(API_TIMEOUT_MS),
    });
    // Only a *coded* 404 is definitive. A network blip or any other status
    // keeps serving (degrade gracefully): every API call refuses it anyway.
    if (res.status === 404) {
      const code = (await res.json().catch(() => null))?.code;
      if (code === "unknown_storefront_host") return "unknown_host";
      if (code === "unknown_storefront_region") return "unknown_region";
    }
  } catch {
    // Fall through: the same degrade as above.
  }

  return "ok";
}

function verdictFor(host: string, region: RegionCode, background: Background): Promise<Verdict> {
  // The primary storefront never needs the host check (ADR-078 decision 2),
  // only a foreign region's. Strip any port (local dev sends `host:3001`).
  if (region === "MY" && PRIMARY_HOSTS.has(host.toLowerCase().split(":")[0])) {
    return Promise.resolve("ok");
  }

  return verdicts.get(`${host}|${region}`, () => loadVerdict(host, region), background);
}

async function loadRedirectRules(previous = new Map<string, RedirectRule>()): Promise<Map<string, RedirectRule>> {
  try {
    const response = await fetch(`${API_BASE_URL}/api/catalog/seo/redirects`, {
      headers: { Accept: "application/json" },
      signal: AbortSignal.timeout(API_TIMEOUT_MS),
    });
    if (!response.ok) return previous;

    const rules: RedirectRule[] = await response.json();
    return new Map(rules.map((r) => [r.from_path, r]));
  } catch {
    // Backend unreachable — keep serving whatever was last cached.
    return previous;
  }
}

function recordHit(fromPath: string): void {
  fetch(`${API_BASE_URL}/api/catalog/seo/redirects/record-hit`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify({ from_path: fromPath }),
  }).catch(() => {
    // Fire-and-forget (addendum 2 decision 15) — a failed hit-count write never blocks the redirect itself.
  });
}

/** The request headers a page sees: the region `proxy.ts` decided, never one the client sent. */
function withRegion(request: NextRequest, region: RegionCode): { request: { headers: Headers } } {
  const headers = new Headers(request.headers);
  headers.set(REGION_HEADER, region);
  return { request: { headers } };
}

/** No such page: Next's 404, in Malaysia's chrome. */
function notFound(request: NextRequest): NextResponse {
  return NextResponse.rewrite(new URL("/_region-not-found", request.url), withRegion(request, "MY"));
}

export async function proxy(request: NextRequest, event: NextFetchEvent) {
  const { pathname, search } = request.nextUrl;
  const background: Background = (work) => event.waitUntil(work);
  const host = request.headers.get("x-forwarded-host") ?? request.headers.get("host") ?? "";

  // ADR-154 2026-12-16 PR 7 addendum, point 11: Malaysia lives at the root.
  if (pathname === "/my" || pathname.startsWith("/my/")) {
    return NextResponse.redirect(new URL((pathname.slice(3) || "/") + search, request.url), 308);
  }

  // `/sg/*` and `/ph/*` render the same routes; the region rides as a request header.
  const { region, rest } = splitRegionPath(pathname);
  if (region !== "MY" && isRootOnlyPath(rest)) {
    return notFound(request);
  }

  // ADR-060 PR-5 — an unrecognised custom domain gets the hard
  // "store unavailable" page, not the fallback storefront. Skipped for
  // the page itself (avoid a rewrite loop).
  const check = host !== "" && pathname !== "/store-unavailable";

  const [verdict, rules] = await Promise.all([
    check ? verdictFor(host, region, background) : ("ok" as const),
    redirectRules.get("rules", loadRedirectRules, background),
  ]);

  // ADR-120 decision 14: a real 503 (what the page itself says), not a 200 a
  // crawler could index.
  if (verdict === "unknown_host") {
    return NextResponse.rewrite(new URL("/store-unavailable", request.url), { status: 503, ...withRegion(request, "MY") });
  }
  if (verdict === "unknown_region") {
    return notFound(request);
  }

  // SEO redirects are written without a prefix and keep the visitor's region.
  const rule = rules.get(rest);

  if (rule) {
    recordHit(rest);
    return NextResponse.redirect(new URL(regionHref(rule.to_path, region), request.url), rule.status_code);
  }

  return region === "MY"
    ? NextResponse.next(withRegion(request, region))
    : NextResponse.rewrite(new URL(rest + search, request.url), withRegion(request, region));
}

/** `images/` is `public/`: a static file needs neither check (ADR-078 2026-11-08 addendum). */
export const config = {
  matcher: ["/((?!api|_next/static|_next/image|images/|favicon.ico|sitemap.xml|robots.txt).*)"],
};
