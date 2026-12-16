import type { Metadata } from "next";
import localFont from "next/font/local";
import { SpeedInsights } from "@vercel/speed-insights/next";
import "./globals.css";
import WebVitals from "@/components/WebVitals";
import Tracking from "@/components/Tracking";
import PromoLinkCapture from "@/components/PromoLinkCapture";
import RegionSuggest from "@/components/RegionSuggest";
import PromoSavedNote from "@/components/PromoSavedNote";
import { SearchProvider } from "@/context/SearchContext";
import { SiteConfigProvider } from "@/context/SiteConfigContext";
import SiteHeader from "@/components/layout/SiteHeader";
import BottomNav from "@/components/layout/BottomNav";
import { getBranding } from "@/lib/branding";
import { getSeoSettings, jsonLdHtml } from "@/lib/seo";
import { spacedBrandName } from "@/lib/brand-name";
import { resolveSiteMeta } from "@/lib/seo-meta";
import { getTheme, themeCss as buildThemeCss } from "@/lib/theme-presets";

// ADR-071 PR1: `force-dynamic` removed. Branding/SEO reads now go
// through Next's Data Cache (`lib/cache.ts` `catalogCache` — 60s
// interim TTL + `catalog` tag) and each has a `safeRead` fallback, so
// the build-time `/_not-found` prerender through this layout no longer
// needs a reachable backend. Removing it is also what lets a route's
// `loading.tsx` fallback and RSC prefetch work at all — an uncached
// `await` in this layout blocks both.

// ADR-063: Space Grotesk (display/headings/CTA) + Inter (body) +
// JetBrains Mono (prices/order numbers/player IDs).
// PRD §16 item 109: committed latin woff2 files, so no build fetches Google Fonts.
const spaceGrotesk = localFont({
  src: "./fonts/space-grotesk-latin.woff2",
  weight: "400 700",
  variable: "--font-space-grotesk",
});

const inter = localFont({
  src: "./fonts/inter-latin.woff2",
  weight: "400 700",
  variable: "--font-inter",
});

const jetbrainsMono = localFont({
  src: "./fonts/jetbrains-mono-latin.woff2",
  weight: "500 700",
  variable: "--font-jetbrains-mono",
});

/**
 * ADR-029 decision 2/5: storefront-wide default meta, falling back to
 * the brand-aware copy when no reseller_seo_settings row (or empty field)
 * exists yet. Tokens resolve live against the resolved brand (ADR-120
 * decision 4). ADR-120 decision 3: `metadataBase` is the brand's own
 * canonical origin, so every page's relative canonical/og:url resolves
 * onto its primary domain — never pekangame.com on an affiliate's site.
 */
export async function generateMetadata(): Promise<Metadata> {
  const [settings, branding] = await Promise.all([getSeoSettings(), getBranding()]);
  const { title, description } = resolveSiteMeta(settings, branding.storeName, branding.region.code);

  return {
    metadataBase: new URL(branding.canonicalOrigin),
    title,
    description,
    openGraph: settings.default_og_image ? { images: [{ url: settings.default_og_image }] } : undefined,
  };
}

export default async function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  // ADR-140 2026-11-22 addendum (2): what this brand offers (menus, drawer)
  // comes with the branding, `branding.capabilities`; nothing is inferred here.
  const [branding, settings] = await Promise.all([getBranding(), getSeoSettings()]);

  const themeCss = buildThemeCss(getTheme(branding.theme));

  // ADR-029 addendum decision 12: Organization JSON-LD, toggled per
  // reseller_seo_settings.schema_organization_enabled.
  // ADR-120 decision 11: url/logo/sameAs from the brand's own data.
  // WhatsApp is a chat link, not a profile page, so it isn't an identity.
  const sameAs = Object.entries(branding.socialLinks)
    .filter(([network, link]) => network !== "whatsapp" && !!link && /^https?:\/\//.test(link))
    .map(([, link]) => link as string);
  // ADR-140 decision 4: people type "pekan game", so the platform's own brand also names its spaced form.
  const alternateName = branding.isPrimary ? spacedBrandName(branding.storeName) : null;
  const organizationJsonLd = settings.schema_organization_enabled
    ? {
        "@context": "https://schema.org",
        "@type": "Organization",
        name: branding.storeName,
        ...(alternateName ? { alternateName } : {}),
        url: branding.canonicalOrigin,
        ...(branding.logoUrl ? { logo: branding.logoUrl } : {}),
        ...(branding.supportEmail ? { email: branding.supportEmail } : {}),
        ...(sameAs.length > 0 ? { sameAs } : {}),
      }
    : null;

  return (
    <html lang="en" className={`${spaceGrotesk.variable} ${inter.variable} ${jetbrainsMono.variable}`}>
      <head>
        <style id="pg-theme-preset" dangerouslySetInnerHTML={{ __html: themeCss }} />
        {organizationJsonLd && (
          <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdHtml(organizationJsonLd) }} />
        )}
      </head>
      <body>
        {/* ADR-071 PR1a: the persistent chrome lives here, not per-page,
          * so a route's `loading.tsx` fallback swaps only the page
          * content — the header and bottom nav never unmount, and there
          * is no double-mounted skeleton. SiteHeader/BottomNav are
          * client components with no server fetch, so they add no
          * Suspense point to the layout. SiteFooter (async) stays
          * per-page — it is below the fold during any navigation. */}
        <SiteConfigProvider value={{ branding }}>
          <SearchProvider>
            <SiteHeader />
            <PromoSavedNote />
            <RegionSuggest />
            {children}
            <BottomNav />
          </SearchProvider>
        </SiteConfigProvider>
        {/* ADR-151: every tracking vendor loads through one module, from
          * the brand's own IDs (no fallback to the primary's). */}
        <Tracking ids={{ ga4: settings.ga_measurement_id, meta: settings.fb_pixel_id, tiktok: settings.tiktok_pixel_id, clarity: settings.clarity_project_id }} skipGa4Purchase={settings.ga4_server_purchase} />
        {/* ADR-071 PR4 decision 12 — Core Web Vitals. SpeedInsights is
          * the dashboard; WebVitals mirrors every measurement to
          * `/api/vitals` so a budget regression is visible in the logs
          * even when Speed Insights sampled a data point out. */}
        <SpeedInsights />
        <WebVitals />
        <PromoLinkCapture />
      </body>
    </html>
  );
}
