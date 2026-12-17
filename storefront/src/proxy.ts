import { NextResponse } from "next/server";
import type { NextFetchEvent, NextRequest } from "next/server";
import { createStaleCache } from "@/lib/stale-cache";
import { REGION_HEADER, isRootOnlyPath, regionHref, splitRegionPath, type RegionCode } from "@/lib/region";
import { isServedPath, parseServedList, type ServedList } from "@/lib/served-path";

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
type Verdict = { kind: "ok"; served: ServedList | null } | { kind: "unknown_host" } | { kind: "unknown_region" };

/** Serve the page: no answer, or an answer without a served list (an older backend). */
const SERVE: Verdict = { kind: "ok", served: null };

const verdicts = createStaleCache<Verdict>({ freshMs: FRESH_MS, staleLimitMs: STALE_LIMIT_MS });

async function loadVerdict(host: string, region: RegionCode): Promise<Verdict> {
  try {
    const res = await fetch(`${API_BASE_URL}/api/catalog/storefront-status`, {
      headers: { Accept: "application/json", "X-Storefront-Host": host, "X-Storefront-Region": region },
      signal: AbortSignal.timeout(API_TIMEOUT_MS),
    });
    // Only a *coded* 404 is definitive. A network blip or any other status
    // keeps serving (degrade gracefully): every API call refuses it anyway.
    const body = await res.json().catch(() => null);
    if (res.status === 404) {
      if (body?.code === "unknown_storefront_host") return { kind: "unknown_host" };
      if (body?.code === "unknown_storefront_region") return { kind: "unknown_region" };
    }
    // ADR-140 2026-12-17 addendum (2), decision 3: what the brand serves here.
    if (res.ok) return { kind: "ok", served: parseServedList(body) };
  } catch {
    // Fall through: the same degrade as above.
  }

  return SERVE;
}

function verdictKey(host: string, region: RegionCode): string {
  const bare = host.toLowerCase().split(":")[0];
  return PRIMARY_HOSTS.has(bare) ? `primary|${region}` : `${bare}|${region}`;
}

/**
 * A page the cached list does not name may have been added since (a game
 * switched on a second ago), so a 404 is decided on a list at most this old,
 * loaded now if need be. It also caps the API calls a burst of junk paths can
 * cause at one per host and region per window.
 */
const NOT_FOUND_LIST_MAX_AGE_MS = 2_000;

function verdictFor(host: string, region: RegionCode, background: Background): Promise<Verdict> {
  // One cached answer per host and region. The primary storefront needed no
  // host check (ADR-078 decision 2); since ADR-140's 2026-12-17 addendum (2)
  // it asks anyway, for the served list, from the same stale-while-revalidate
  // cache, so a visitor waits only on an empty cache. All primary hostnames
  // share one entry. Strip any port (local dev sends `host:3001`).
  return verdicts.get(verdictKey(host, region), () => loadVerdict(host, region), background);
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
    check ? verdictFor(host, region, background) : SERVE,
    redirectRules.get("rules", loadRedirectRules, background),
  ]);

  // ADR-120 decision 14: a real 503 (what the page itself says), not a 200 a
  // crawler could index.
  if (verdict.kind === "unknown_host") {
    return NextResponse.rewrite(new URL("/store-unavailable", request.url), { status: 503, ...withRegion(request, "MY") });
  }
  if (verdict.kind === "unknown_region") {
    return notFound(request);
  }

  // SEO redirects are written without a prefix and keep the visitor's region.
  const rule = rules.get(rest);

  if (rule) {
    recordHit(rest);
    return NextResponse.redirect(new URL(regionHref(rule.to_path, region), request.url), rule.status_code);
  }

  // ADR-140 2026-12-17 addendum (2), decision 3: after the redirects, so a
  // retired slug still moves to its new page. In the visitor's region, so the
  // 404 page links back to the store they were in.
  if (verdict.kind === "ok" && verdict.served && !isServedPath(rest, verdict.served)) {
    const recheck = await verdicts.current(verdictKey(host, region), () => loadVerdict(host, region), NOT_FOUND_LIST_MAX_AGE_MS);
    if (recheck.kind === "ok" && recheck.served && !isServedPath(rest, recheck.served)) {
      return NextResponse.rewrite(new URL("/_region-not-found", request.url), withRegion(request, region));
    }
  }

  return region === "MY"
    ? NextResponse.next(withRegion(request, region))
    : NextResponse.rewrite(new URL(rest + search, request.url), withRegion(request, region));
}

/** `images/` is `public/`: a static file needs neither check (ADR-078 2026-11-08 addendum). */
export const config = {
  matcher: ["/((?!api|_next/static|_next/image|images/|favicon.ico|sitemap.xml|robots.txt).*)"],
};
