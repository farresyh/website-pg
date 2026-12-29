/**
 * ADR-151 decision 3: the one list of tracking vendors. The adapters
 * (`adapters.ts`) and the storefront CSP (`lib/csp.ts`, read by
 * `next.config.ts`) both come from here, so a vendor can't be loaded by
 * the page while its hosts are missing from the policy. Plain data only:
 * `next.config.ts` imports it at build time.
 *
 * Hosts were checked against each vendor's docs on 2026-11-29; the Meta
 * and TikTok lists are confirmed with real IDs in a browser after the
 * founder registers them (ADR-151, Consequence to track).
 */

export type VendorKey = "ga4" | "meta" | "tiktok" | "clarity";

export interface VendorHosts {
  script: readonly string[];
  connect: readonly string[];
  img: readonly string[];
  /** Where the vendor's script posts a hidden form, into a hidden iframe: both directives, or the browser drops the event. */
  form?: readonly string[];
}

export const VENDORS: Record<VendorKey, VendorHosts> = {
  ga4: {
    script: ["https://www.googletagmanager.com"],
    connect: [
      "https://www.googletagmanager.com",
      "https://*.google-analytics.com",
      // A wildcard doesn't cover the bare host, so both are listed.
      "https://analytics.google.com",
      "https://*.analytics.google.com",
    ],
    img: ["https://www.googletagmanager.com", "https://*.google-analytics.com"],
  },
  meta: {
    script: ["https://connect.facebook.net"],
    connect: ["https://www.facebook.com", "https://connect.facebook.net"],
    img: ["https://www.facebook.com"],
    // Chrome sends every event this way (ADR-151 2026-12-29 addendum).
    form: ["https://www.facebook.com"],
  },
  tiktok: {
    script: ["https://analytics.tiktok.com"],
    connect: ["https://analytics.tiktok.com", "https://analytics-ipv6.tiktokw.us"],
    img: ["https://analytics.tiktok.com"],
  },
  // Microsoft's Clarity CSP guide (ADR-151 decision 15; owned brands only).
  clarity: {
    script: ["https://*.clarity.ms", "https://c.bing.com"],
    connect: ["https://*.clarity.ms", "https://c.bing.com"],
    img: ["https://*.clarity.ms", "https://c.bing.com"],
  },
};

/**
 * TikTok's purchase event. Its pixel help says CompletePayment; its Events
 * API examples say Purchase. ADR-151 decision 5: one name on both channels,
 * confirmed in TikTok Test Events before release.
 */
export const TIKTOK_PURCHASE_EVENT = "CompletePayment";

/**
 * ADR-151 decision 4: the same charset rule the backend's `PixelId` rule
 * applies on save. Re-checked here so an ID that slipped past it is dropped
 * instead of reaching a vendor loader.
 */
export const TRACKING_ID_PATTERN = /^[A-Za-z0-9._-]{1,64}$/;

/** Every host of every vendor for one CSP directive, de-duplicated. */
export function vendorHosts(kind: keyof VendorHosts): string[] {
  return [...new Set(Object.values(VENDORS).flatMap((v) => v[kind] ?? []))];
}
