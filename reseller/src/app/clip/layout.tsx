import type { Metadata } from "next";
import localFont from "next/font/local";
import { ClipLocaleProvider } from "@/components/clip/ClipLocale";
import { CLIP_BRAND } from "@/lib/clip/brand";
import { serverLocale } from "@/lib/clip/server-locale";

/**
 * ADR-148 (PekanClip): served only on the `clippers.` host, where `proxy.ts` rewrites `/x` to
 * `/clip/x`; the portal and onboarding hosts 404 `/clip`. Not indexed until sign-ups open.
 */
export const metadata: Metadata = {
  title: CLIP_BRAND.name,
  description: "Clip PekanGame creator campaigns on TikTok (YouTube Shorts coming soon) and get paid per 1,000 views.",
  robots: { index: false, follow: false },
  // The official logo kit v1.0 (founder, 2026-12-07), under /images/clip rather than the site root:
  // the root /favicon.ico is the portal's, and this layout only runs on the clippers host.
  // 16/32 px are the kit's simplified drawing; the .ico also holds the full 48 px one.
  icons: {
    icon: [
      { url: "/images/clip/favicon.ico", sizes: "48x48" },
      { url: "/images/clip/favicon.svg", type: "image/svg+xml" },
      { url: "/images/clip/favicon-32x32.png", sizes: "32x32", type: "image/png" },
      { url: "/images/clip/favicon-16x16.png", sizes: "16x16", type: "image/png" },
    ],
    apple: [{ url: "/images/clip/apple-touch-icon-180x180.png", sizes: "180x180", type: "image/png" }],
  },
  manifest: "/images/clip/site.webmanifest",
};

// ADR-148 F1: the storefront's three fonts, copied in by scripts/sync-shared-files.mjs.
const display = localFont({ src: "../fonts/clip-space-grotesk-latin.woff2", weight: "300 700", variable: "--pc-font-display" });
const body = localFont({ src: "../fonts/clip-inter-latin.woff2", weight: "100 900", variable: "--pc-font-body" });
const mono = localFont({ src: "../fonts/clip-jetbrains-mono-latin.woff2", weight: "100 800", variable: "--pc-font-mono" });

export default async function ClipLayout({ children }: { children: React.ReactNode }) {
  const locale = await serverLocale();

  return (
    <ClipLocaleProvider locale={locale}>
      <div className={`${display.variable} ${body.variable} ${mono.variable} font-pc-body`}>{children}</div>
    </ClipLocaleProvider>
  );
}
