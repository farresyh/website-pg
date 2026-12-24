import { NextResponse } from "next/server";
import type { NextRequest } from "next/server";
import { SESSION_COOKIE_NAME } from "@/lib/auth";
import { CLIP_SESSION_COOKIE } from "@/lib/clip/session";
import { DEFAULT_LOCALE, LOCALE_COOKIE, LOCALE_HEADER, isCampaignPage, isClipLocale, isClippersHost, parseLocalizedPath } from "@/lib/clip/locale-path";

/**
 * Next.js 16 renamed `middleware.ts` to `proxy.ts` (same mechanism).
 *
 * OPTIMISTIC redirect only (fast UX), NOT a security boundary — the
 * Laravel `affiliate` guard authorizes every API call
 * (foundation-security.md §1). Do not add real permission logic here.
 *
 * ADR-133 decision 4: the same app also serves the public reseller
 * application on its own host. The onboarding host (`onboarding.…`, so
 * `onboarding.localhost:3002` works in development) serves only `/apply`
 * and `/onboard/…`, never indexed; the portal host serves neither.
 *
 * ADR-148 (PekanClip): the `clippers.` host serves only the clipper pages, which live under
 * `/clip/*` and are reached by rewriting `/x` to `/clip/x` (so `/login`, `/set-password` and
 * `/forgot-password` there are the clipper ones). Every other host 404s `/clip`. Signed-out
 * visitors to `/dashboard` go to `/login`; the backend still authorizes every call.
 */
// The public language pages (`/`, `/terms`, `/privacy` and their `/id`, `/en` forms) are parseLocalizedPath()'s.
const CLIP_PUBLIC = new Set(["/signup", "/login", "/set-password", "/forgot-password", "/auth/google"]);
const CLIP_SIGNED_IN = new Set(["/dashboard", "/clips", "/earnings", "/accounts", "/profile"]);

function clipperHost(request: NextRequest): NextResponse {
  const { pathname } = request.nextUrl;
  const path = pathname.length > 1 ? pathname.replace(/\/+$/, "") : pathname;
  const hasSession = request.cookies.has(CLIP_SESSION_COOKIE);
  // SEO/GEO addendum G2: a public page's language is in its URL; every other page's is the cookie.
  let localized = parseLocalizedPath(path);

  // P1: `/campaigns` and `/campaigns/<id>` are one address for everyone. A signed-in clipper gets the
  // panel's page (on the plain URL, in their cookie's language), anyone else the public one.
  const campaign = localized !== null && isCampaignPage(localized.page);
  if (campaign && hasSession && localized) {
    if (localized.page !== path) return NextResponse.redirect(new URL(localized.page, request.url));
    localized = null;
  }

  // G8: the signed-in home moved from /home to /dashboard.
  if (path === "/home") {
    return NextResponse.redirect(new URL("/dashboard", request.url));
  }
  if (localized === null && !campaign && !CLIP_PUBLIC.has(path) && !CLIP_SIGNED_IN.has(path)) {
    return new NextResponse("Not found", { status: 404 });
  }
  if (CLIP_SIGNED_IN.has(path) && !hasSession) {
    // G8: come back here after signing in (the login page accepts only a signed-in clipper path).
    const login = new URL("/login", request.url);
    login.searchParams.set("next", path);
    return NextResponse.redirect(login);
  }
  if (hasSession && (path === "/login" || path === "/signup")) {
    return NextResponse.redirect(new URL("/dashboard", request.url));
  }

  const saved = request.cookies.get(LOCALE_COOKIE)?.value;
  const locale = localized?.locale ?? (isClipLocale(saved) ? saved : DEFAULT_LOCALE);
  const headers = new Headers(request.headers);
  headers.set(LOCALE_HEADER, locale);

  const url = request.nextUrl.clone();
  const page = localized?.page ?? path;
  // The public campaign pages live under `/clip/browse`; `/clip/campaigns` is the panel's.
  url.pathname = page === "/" ? "/clip" : `/clip${localized ? page.replace(/^\/campaigns/, "/browse") : page}`;
  const response = NextResponse.rewrite(url, { request: { headers } });
  if (localized) {
    // The page's URL chose the language: sign-up and the signed-in pages continue in it.
    response.cookies.set(LOCALE_COOKIE, locale, { path: "/", maxAge: 31_536_000, sameSite: "lax" });
  } else {
    // G4: only the public language pages may be indexed, and their own metadata says when (G3).
    response.headers.set("X-Robots-Tag", "noindex, nofollow");
  }
  return response;
}

const isClipPath = (pathname: string) => pathname === "/clip" || pathname.startsWith("/clip/");
const isApplicationPath = (pathname: string) =>
  pathname === "/apply" || pathname.startsWith("/apply/") || pathname.startsWith("/onboard/");

export function proxy(request: NextRequest) {
  const { pathname } = request.nextUrl;
  const host = (request.headers.get("host") ?? "").toLowerCase();
  if (isClippersHost(host)) {
    return clipperHost(request);
  }
  if (isClipPath(pathname)) {
    return new NextResponse("Not found", { status: 404 });
  }

  const onOnboardingHost = host.startsWith("onboarding.");

  if (onOnboardingHost) {
    if (!isApplicationPath(pathname)) {
      return NextResponse.redirect(new URL("/apply", request.url));
    }
    const response = NextResponse.next();
    response.headers.set("X-Robots-Tag", "noindex, nofollow");
    return response;
  }

  if (isApplicationPath(pathname)) {
    return new NextResponse("Not found", { status: 404 });
  }

  const hasSession = request.cookies.has(SESSION_COOKIE_NAME);

  // `/impersonate` is an entry point like `/login` — it arrives with no
  // gate cookie yet (the admin opens it with a token in the URL hash)
  // and sets its own session.
  // `/set-password` arrives from an emailed invite link with no gate
  // cookie yet — it is an entry point like `/login` (ADR-058 set-password
  // addendum).
  const isEntryPoint =
    pathname === "/login" ||
    pathname === "/impersonate" ||
    pathname === "/set-password" ||
    // ADR-058 2026-11-12 addendum: asked for before signing in.
    pathname === "/forgot-password";

  if (!hasSession && !isEntryPoint) {
    return NextResponse.redirect(new URL("/login", request.url));
  }

  if (hasSession && pathname === "/login") {
    return NextResponse.redirect(new URL("/dashboard", request.url));
  }

  return NextResponse.next();
}

export const config = {
  // Everything except Next internals, the API route handlers, and static
  // files. `images/` holds public artwork (the payment marks, ADR-128);
  // the image optimizer fetches it without the session cookie, so it must
  // not be sent to /login. `robots.txt`, `sitemap.xml` and `llms.txt` answer per host
  // themselves (ADR-148 SEO/GEO addendum G7).
  matcher: ["/((?!_next/static|_next/image|favicon.ico|images/|videos/|api/|robots\\.txt|sitemap\\.xml|llms\\.txt).*)"],
};
