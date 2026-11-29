import { vendorHosts } from "./tracking/vendors.ts";

/**
 * The storefront Content-Security-Policy, read by `next.config.ts`.
 *
 * ADR-101 decision 8 (narrowed, its 2026-09-16 addendum 3): a static
 * policy, not a per-request nonce, because a nonce forces every page to
 * render dynamically and would undo ADR-071 PR1. `'unsafe-inline'` stays
 * on script-src/style-src for Next's hydration payload and the JSON-LD /
 * theme inline tags; what the policy stops is an unrecognised script
 * *source*.
 *
 * ADR-151 decision 3: the tracking vendors' hosts come from the same
 * registry the adapters use (`csp.test.ts` checks every one is here).
 */
export function buildCsp({ isDev, apiOrigin }: { isDev: boolean; apiOrigin: string | null }): string {
  const api = apiOrigin ? ` ${apiOrigin}` : "";
  const hosts = (kind: "script" | "connect" | "img") => {
    const list = vendorHosts(kind);
    return list.length ? ` ${list.join(" ")}` : "";
  };
  return [
    "default-src 'self'",
    // React needs eval() in development for stack traces (Next's CSP guide); never in production.
    `script-src 'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ""}${hosts("script")} https://challenges.cloudflare.com`,
    // ADR-123: Cloudflare Turnstile on the Game ID Checker runs in an iframe.
    "frame-src https://challenges.cloudflare.com",
    "style-src 'self' 'unsafe-inline'",
    `img-src 'self' data: blob: https://cdn.pekangame.space${api}${hosts("img")}`,
    "font-src 'self'",
    `connect-src 'self'${api}${hosts("connect")}`,
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'self'",
    "upgrade-insecure-requests",
  ].join("; ");
}
