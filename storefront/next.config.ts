import type { NextConfig } from "next";
import { buildCsp, reverbOrigin } from "./src/lib/csp";

/**
 * `next/image` refuses any remote host not listed here (HTTP 400 from
 * the optimizer, silent broken <img> on the page). Admin-uploaded
 * images (hero slides, game thumbnails, gallery) are served from the
 * backend's `/storage/**`, so the backend host — whatever
 * NEXT_PUBLIC_API_URL points at — must be allowed, alongside the local
 * dev hosts.
 */
const apiHost = process.env.NEXT_PUBLIC_API_URL
  ? new URL(process.env.NEXT_PUBLIC_API_URL).hostname
  : null;

/**
 * The CSP below needs the real scheme, not an assumed `https://` — e2e's
 * throwaway backend (`e2e/tests/constants.ts` `BACKEND_URL`) and local
 * dev's Herd/`php artisan serve` both run on plain `http://`. Hardcoding
 * `https://` here silently CSP-blocks every browser fetch to the backend
 * on any non-https `NEXT_PUBLIC_API_URL` — found live via the e2e suite
 * (5 Playwright specs failed on this exact bug, PR #224).
 */
const apiOrigin = process.env.NEXT_PUBLIC_API_URL
  ? new URL(process.env.NEXT_PUBLIC_API_URL).origin
  : null;

// React needs eval() in development mode for stack-trace reconstruction
// (Next's own CSP guide) — never used in production, so this only ever
// loosens dev/e2e, not the deployed policy.
const isDev = process.env.NODE_ENV !== "production";

// ADR-101 decision 8 + ADR-151 decision 3: the policy and its reasoning
// live in src/lib/csp.ts, built from the tracking vendor registry.
const cspDirectives = buildCsp({ isDev, apiOrigin, socketOrigin: reverbOrigin(process.env) });

const nextConfig: NextConfig = {
  poweredByHeader: false,
  async headers() {
    return [
      {
        source: "/(.*)",
        headers: [
          { key: "Content-Security-Policy", value: cspDirectives },
          { key: "X-Content-Type-Options", value: "nosniff" },
          // PRD §16 item 110.
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
          { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
        ],
      },
      {
        // A repeat visit shouldn't fetch 20 bank logos again. Rename a file to replace it sooner.
        source: "/images/banks/:file*",
        headers: [{ key: "Cache-Control", value: "public, max-age=2592000" }],
      },
    ];
  },
  images: {
    remotePatterns: [
      ...(apiHost
        ? ([{ protocol: "https" as const, hostname: apiHost, pathname: "/storage/**" }])
        : []),
      {
        protocol: "https",
        hostname: "kedairuncit-backend.test",
        port: "",
        pathname: "/storage/**",
      },
      {
        protocol: "http",
        hostname: "127.0.0.1",
        port: "8000",
        pathname: "/storage/**",
      },
      // ADR-095 — gallery/logo/hero images served from R2 via this
      // custom domain once GALLERY_DISK=r2_gallery; unrelated to the
      // apiHost pattern above, which only ever covers /storage/**.
      {
        protocol: "https",
        hostname: "cdn.pekangame.space",
      },
    ],
    // Herd's *.test domains resolve to 127.0.0.1 — Next.js's upstream-image
    // SSRF guard blocks any private-IP resolution by default. Dev-only: a
    // production backend host won't resolve to a private IP, so this stays
    // off in production builds rather than blanket-disabling the guard.
    dangerouslyAllowLocalIP: process.env.NODE_ENV !== "production",
  },
};

export default nextConfig;
