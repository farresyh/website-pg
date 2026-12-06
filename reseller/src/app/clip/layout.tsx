import type { Metadata } from "next";
import localFont from "next/font/local";
import { ClipLocaleProvider } from "@/components/clip/ClipLocale";
import { serverLocale } from "@/lib/clip/server-locale";

/**
 * ADR-148 (PekanClip): served only on the `clippers.` host, where `proxy.ts` rewrites `/x` to
 * `/clip/x`; the portal and onboarding hosts 404 `/clip`. Not indexed until sign-ups open.
 */
export const metadata: Metadata = {
  title: "PekanClip",
  description: "Clip PekanGame creator campaigns on TikTok and YouTube Shorts and get paid per 1,000 views.",
  robots: { index: false, follow: false },
  // Interim "PC" mark (founder, 2026-12-06) until the official logo exists; the clippers host
  // only, so the portal keeps its own favicon. Made once with next/og from the share card's font.
  icons: {
    icon: [
      { url: "/images/clip/pekanclip-icon-32.png", sizes: "32x32", type: "image/png" },
      { url: "/images/clip/pekanclip-icon-512.png", sizes: "512x512", type: "image/png" },
    ],
    apple: [{ url: "/images/clip/pekanclip-icon-180.png", sizes: "180x180", type: "image/png" }],
  },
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
