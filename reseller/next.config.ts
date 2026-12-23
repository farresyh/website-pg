import type { NextConfig } from "next";

/**
 * ADR-101 decision 8 (narrowed — see docs/adr.md's 2026-09-16 addendum 3,
 * `storefront/next.config.ts` carries the full reasoning). No nonce (would
 * force dynamic rendering app-wide for no real benefit here — this app
 * loads no third-party script host at all). `'unsafe-inline'` stays for
 * script-src/style-src — Next's own hydration payload is inline by
 * construction; nothing in this app injects admin- or user-controlled
 * script content.
 */
/**
 * The CSP below needs the real scheme, not an assumed `https://` — e2e's
 * throwaway backend and local dev's Herd/`php artisan serve` both run on
 * plain `http://`. Hardcoding `https://` silently CSP-blocks every
 * browser fetch to the backend on a non-https `NEXT_PUBLIC_API_URL` —
 * found live via the e2e suite (PR #224).
 */
const apiOrigin = process.env.NEXT_PUBLIC_API_URL
  ? new URL(process.env.NEXT_PUBLIC_API_URL).origin
  : null;

// React needs eval() in development mode for stack-trace reconstruction
// (Next's own CSP guide) — never used in production, so this only ever
// loosens dev/e2e, not the deployed policy.
const isDev = process.env.NODE_ENV !== "production";

// ADR-133 PR 3b: the public reseller application loads Cloudflare Turnstile (a script and its
// iframe). Only those pages and the PekanClip host get it; the signed-in portal still loads no third-party script.
const csp = (turnstile: boolean) => [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ""}${turnstile ? " https://challenges.cloudflare.com" : ""}`,
  ...(turnstile ? ["frame-src https://challenges.cloudflare.com"] : []),
  "style-src 'self' 'unsafe-inline'",
  // ADR-148 PR 7 (C2): a connected TikTok account's picture loads from TikTok's own CDN, never stored.
  `img-src 'self' data: blob: https://cdn.pekangame.space https://*.tiktokcdn.com https://*.tiktokcdn-us.com${apiOrigin ? ` ${apiOrigin}` : ""}`,
  "font-src 'self'",
  `connect-src 'self'${apiOrigin ? ` ${apiOrigin}` : ""}`,
  "object-src 'none'",
  "base-uri 'self'",
  "form-action 'self'",
  "frame-ancestors 'self'",
  "upgrade-insecure-requests",
].join("; ");

const nextConfig: NextConfig = {
  poweredByHeader: false,
  // ADR-148 SEO/GEO addendum G6: the share card reads its fonts and mascot from disk at runtime.
  outputFileTracingIncludes: { "/api/clip-og": ["./src/lib/clip/og/**", "./public/images/clip/pekanclip-horizontal.svg"] },
  // ADR-131 decision 3: the page moved from /wallet to /balance. A CHIP purchase
  // started before the release still returns to /wallet?topup=… (up to 30 minutes),
  // and the query string is carried over.
  async redirects() {
    return [{ source: "/wallet", destination: "/balance", permanent: true }];
  },
  async headers() {
    return [
      {
        source: "/(.*)",
        headers: [
          { key: "Content-Security-Policy", value: csp(false) },
          { key: "X-Content-Type-Options", value: "nosniff" },
          // PRD §16 item 110.
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
          { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
        ],
      },
      // Later entries override the same key (Next's headers docs), so these win on the application pages.
      ...["/apply", "/apply/:path*", "/onboard/:path*"].map((source) => ({
        source,
        headers: [{ key: "Content-Security-Policy", value: csp(true) }],
      })),
      // PekanClip's sign-up needs Turnstile too. The whole host, not `/signup`: the policy belongs to the
      // document first loaded, and the landing, sign-in and Google return reach `/signup` without a new one.
      {
        source: "/(.*)",
        has: [{ type: "host" as const, value: "clippers\\..*" }],
        headers: [{ key: "Content-Security-Policy", value: csp(true) }],
      },
    ];
  },
};

export default nextConfig;
