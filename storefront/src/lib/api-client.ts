import { unstable_rethrow } from "next/navigation";
import { REGION_HEADER, isRegionCode, splitRegionPath, type RegionCode } from "@/lib/region";

/**
 * Thin fetch wrapper around the Laravel backend API — mirrors
 * admin/src/lib/api-client.ts. All money/pricing logic lives in
 * Laravel (ORD-9): this client never computes or trusts a
 * price/fee/profit value itself, only forwards requests and surfaces
 * whatever the backend returns. Guest checkout (ADR-011) — no auth
 * token concept for most of this app; `token` below exists only for
 * ADR-027's membership session token (MembershipSessionTokenService),
 * a deliberately different, lighter mechanism than admin's Sanctum
 * Bearer token — see lib/membership-session.ts for why this is
 * localStorage, not admin's sessionStorage.
 */

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

/**
 * ADR-060 PR-3: the storefront calls this backend directly from both the
 * browser and SSR, so the visitor's own domain (`shop.acme.com`) never
 * arrives as the HTTP `Host` — it is `api.pekangame.space` on every call.
 * We forward it in `X-Storefront-Host` (which `ResolveStorefrontBrand`
 * reads) and, for cached SSR reads, also as a `__brand` query param so
 * Next's Data Cache keys per brand even if it does not vary on headers.
 * The backend ignores `__brand`.
 *
 *  - browser: `window.location.host` (the address bar).
 *  - SSR:     the incoming request's forwarded host, via `next/headers`.
 *             Dynamically imported and guarded so this shared module
 *             never pulls `next/headers` into a client bundle. Reading it
 *             opts the route into dynamic rendering — inherent to a
 *             multi-tenant storefront.
 *  - build / no request scope: undefined — the backend falls back to
 *             `Affiliate::primary()`.
 *
 * ADR-154 2026-12-16 PR 7b addendum, point 2: the region travels the same way,
 * `X-Storefront-Region` plus a `__region` partition. On the server it is the
 * header `proxy.ts` set; in the browser, the address bar's prefix (a fetch, not
 * a render). No request scope is Malaysia, as the backend's no header is.
 */
async function resolveStorefront(): Promise<{ host: string | undefined; region: RegionCode }> {
  if (typeof window !== "undefined") {
    return { host: window.location.host || undefined, region: splitRegionPath(window.location.pathname).region };
  }

  try {
    const { headers } = await import("next/headers");
    const h = await headers();
    const region = h.get(REGION_HEADER);
    return { host: h.get("x-forwarded-host") ?? h.get("host") ?? undefined, region: isRegionCode(region) ? region : "MY" };
  } catch (err) {
    // `headers()` bails out of prerendering by throwing — let that
    // through so Next marks the route dynamic (a multi-tenant shell is
    // inherently per-request), rather than swallowing it and hanging
    // the build. A genuine non-request context (unit test, script)
    // falls through to `undefined` → the backend uses Affiliate::primary().
    unstable_rethrow(err);
    return { host: undefined, region: "MY" };
  }
}

/** The region this request is for: what `apiFetch` sends, for a page that needs it without a read. */
export async function requestRegion(): Promise<RegionCode> {
  return (await resolveStorefront()).region;
}

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string | undefined,
    message: string,
    public retryAfter: string | null = null,
    /** Laravel's per-field validation messages (422), e.g. `errors.promo_code`. */
    public errors: Record<string, string[]> | null = null,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

interface RequestOptions extends Omit<RequestInit, "body"> {
  body?: unknown;
  token?: string;
  /** Next.js Data Cache config — see lib/cache.ts's `catalogCache` (ADR-071 PR1). */
  next?: { revalidate?: number | false; tags?: string[] };
  /** A read for another region than the request's (the sitemap lists every region's pages). */
  region?: RegionCode;
}

export async function apiFetch<T>(path: string, { body, token, headers, region: regionOverride, ...init }: RequestOptions = {}): Promise<T> {
  const storefront = await resolveStorefront();
  const storefrontHost = storefront.host;
  const region = regionOverride ?? storefront.region;

  let url = `${API_BASE_URL}${path}`;
  if (init.next) {
    // Cached SSR read — pin the brand and region into the URL so each gets
    // its own Data Cache entry regardless of header-keying behaviour.
    const pins = [...(storefrontHost ? [`__brand=${encodeURIComponent(storefrontHost)}`] : []), `__region=${region}`];
    url += (path.includes("?") ? "&" : "?") + pins.join("&");
  }

  const response = await fetch(url, {
    ...init,
    // 2026-09-29 audit K-6: no timeout meant a hung backend held the SSR
    // render / spinner forever. 20s sits above the backend's own slowest
    // path (MLBB player validation, ~17s worst case).
    signal: init.signal ?? AbortSignal.timeout(20_000),
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(storefrontHost ? { "X-Storefront-Host": storefrontHost } : {}),
      "X-Storefront-Region": region,
      ...headers,
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  const payload = await response.json().catch(() => null);

  if (!response.ok) {
    throw new ApiError(
      response.status,
      payload?.code,
      payload?.message ?? `Request to ${path} failed (${response.status})`,
      response.headers.get("Retry-After"),
      payload?.errors ?? null,
    );
  }

  return payload as T;
}

/**
 * A non-JSON read (our QR image, ADR-022 2026-12-14 second addendum,
 * decision 7), with the same brand header as `apiFetch`: an `<img>` pointed
 * at the API could not send it, so an affiliate's order would 404.
 */
export async function apiFetchText(path: string): Promise<string> {
  const storefrontHost = (await resolveStorefront()).host;
  const response = await fetch(`${API_BASE_URL}${path}`, {
    signal: AbortSignal.timeout(20_000),
    headers: storefrontHost ? { "X-Storefront-Host": storefrontHost } : {},
  });

  if (!response.ok) {
    throw new ApiError(response.status, undefined, `Request to ${path} failed (${response.status})`, response.headers.get("Retry-After"));
  }

  return response.text();
}
