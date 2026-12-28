import { z } from "zod";
import { apiFetch, requestRegion } from "@/lib/api-client";
import { REGIONS, isRegionCode, type RegionCode } from "@/lib/region";
import type { Currency, Money } from "@/lib/money";
import { MoneyWireSchema } from "@/lib/money";
import { parseResponse } from "@/lib/schema-validation";
import { catalogCache, safeRead } from "@/lib/cache";
import { SITE_URL } from "@/lib/site";
import { DEFAULT_THEME_ID } from "@/lib/theme-presets";

/**
 * ADR-028 + its 2026-08-22 addendum — real store branding/footer/legal
 * content, replacing SiteFooter.tsx's hardcoded FOOTER_COLUMNS/
 * SOCIAL_LINKS and the three previously-nonexistent legal pages.
 * `{store_name}` is already substituted server-side (BrandingController)
 * — nothing here re-does that.
 *
 * ADR-044: schemas are the source of truth for the wire shapes below.
 */

const BrandingFooterGameWireSchema = z.object({
  id: z.number(),
  name: z.string(),
  slug: z.string(),
});

const BrandingWireSchema = z.object({
  store_name: z.string(),
  // ADR-120 decision 2: the brand's own public origin (its primary
  // domain), never the request host. Optional so an older backend parses.
  canonical_origin: z.url().optional(),
  description: z.string().nullable(),
  // ADR-060 PR-6: the brand's uploaded logo, derived server-side from
  // `affiliate_branding.logo_path` (a full URL on the backend host), or
  // null to fall back to the placeholder mark.
  logo_url: z.string().nullable(),
  favicon_url: z.string().nullable().optional(),
  // ADR-150: the brand's theme id. Optional so an older backend still parses.
  theme: z.string().nullable().optional(),
  support_email: z.string().nullable(),
  support_phone: z.string().nullable(),
  // ADR-116 decision 6 — the platform customer-support number for the
  // order status page's WhatsApp buttons. Optional so an older backend still parses.
  order_support_phone: z.string().nullable().optional(),
  telegram_contact_link: z.string().nullable(),
  social_links: z
    .object({
      facebook: z.string().optional(),
      instagram: z.string().optional(),
      tiktok: z.string().optional(),
      youtube: z.string().optional(),
      whatsapp: z.string().optional(),
    })
    .nullable(),
  footer_text: z.string().nullable(),
  footer_games: z.array(BrandingFooterGameWireSchema),
  // ADR-131 decision 20: per domain, false only on a branded domain not yet approved for payments.
  // Optional so an older backend parses, and absent means payments are open.
  payments_enabled: z.boolean().optional(),
  // ADR-140 decision 4: true only for the platform's own brand. Optional so an older backend parses; absent means false.
  is_primary: z.boolean().optional(),
  // ADR-140 2026-11-22 addendum (2): what this brand offers, from the backend's
  // BrandCapabilities (the same rule each feature's endpoint uses). Optional so
  // an older backend parses; absent means every feature is off.
  capabilities: z
    .object({
      membership: z.boolean(),
      joki: z.boolean(),
      // ADR-141 decision 3. Optional so a backend from before item 187 PR 3b parses.
      night_market: z.boolean().optional(),
      price_list: z.boolean(),
      check_id: z.boolean(),
      // ADR-133 2026-12-28 addendum. Optional so an older backend parses; absent means false.
      partnership: z.boolean().optional(),
      // ADR-148 SEO/GEO addendum G8. Optional so an older backend parses; absent means false.
      pekanclip: z.boolean().optional(),
    })
    .optional(),
  // Settings → Platform: the delivery promise and the WhatsApp team's hours, the same on every brand.
  delivery_estimate: z.string().optional(),
  support_hours: z.string().nullable().optional(),
  // ADR-154 2026-12-16 PR 7 addendum, points 4 and 13: the request's region and
  // every region the brand sells in. Optional so an older backend parses (Malaysia).
  region: z
    .object({
      code: z.string(),
      open: z.boolean(),
      // PR 7b addendum, points 15–16: MYR amounts the copy uses, converted; null while closed.
      display: z
        .object({ savings_badge_from_money: MoneyWireSchema, spend_picks_money: z.array(MoneyWireSchema), spend_default_money: MoneyWireSchema })
        .nullable()
        .optional(),
    })
    .optional(),
  regions: z.array(z.string()).optional(),
  company: z.object({ name: z.string().nullable(), reg_no: z.string().nullable(), address: z.string().nullable() }).nullable().optional(),
});

export interface BrandCapabilities {
  membership: boolean;
  joki: boolean;
  nightMarket: boolean;
  priceList: boolean;
  checkId: boolean;
  /** ADR-133 2026-12-28 addendum: `/partnership`, the primary brand's page for new resellers. */
  partnership: boolean;
  /** ADR-148 G8: the primary brand links to PekanClip once it has launched. */
  pekanclip: boolean;
}

const NO_CAPABILITIES: BrandCapabilities = { membership: false, joki: false, nightMarket: false, priceList: false, checkId: false, partnership: false, pekanclip: false };

/** The copy's MYR amounts in the region's currency (ADR-154 PR 7b addendum, points 15–16). */
export interface RegionDisplay {
  savingsBadgeFrom: Money;
  spendPicks: Money[];
  spendDefault: Money;
}

export interface Branding {
  storeName: string;
  /** No trailing slash. Every canonical/sitemap/robots/llms/JSON-LD URL starts here. */
  canonicalOrigin: string;
  description: string | null;
  logoUrl: string | null;
  faviconUrl: string | null;
  theme: string;
  supportEmail: string | null;
  supportPhone: string | null;
  orderSupportPhone: string | null;
  socialLinks: { facebook?: string; instagram?: string; tiktok?: string; youtube?: string; whatsapp?: string };
  footerText: string | null;
  footerGames: { id: number; name: string; slug: string }[];
  /** ADR-131: false hides nothing but the pay buttons; the server refuses the payment too. */
  paymentsEnabled: boolean;
  /** ADR-140: the platform's own brand (one row, DB-enforced). Organization `alternateName` is its only. */
  isPrimary: boolean;
  /**
   * ADR-140 2026-11-22 addendum (2): the one answer to "does this brand offer X".
   * Every page, menu, sitemap row and claim reads it; nothing infers a feature
   * from another endpoint's shape.
   */
  capabilities: BrandCapabilities;
  /** e.g. "Average delivery: 1–5 minutes". Null on an older backend: say nothing rather than guess. */
  deliveryEstimate: string | null;
  /** When the WhatsApp team answers, e.g. "11am – 2am daily", or null when not set. */
  supportHours: string | null;
  /** The region this page is for; `open` false shows no price (ADR-154 PR 7 addendum, point 4). */
  region: { code: RegionCode; currency: Currency; open: boolean; display: RegionDisplay | null };
  /** Every region the brand sells in, Malaysia first: hreflang, the sitemap and the popup read it. */
  regions: RegionCode[];
  /**
   * ADR-140 2026-12-17 addendum (2), decision 2: the operating company, on the
   * primary brand only (null elsewhere). The one gate for Organization
   * `legalName` and the `llms.txt` company facts.
   */
  company: { name: string; regNo: string | null; address: string | null } | null;
}

const BRANDING_FALLBACK: Branding = {
  storeName: "PekanGame",
  canonicalOrigin: SITE_URL,
  description: null,
  logoUrl: null,
  faviconUrl: null,
  theme: DEFAULT_THEME_ID,
  supportEmail: null,
  supportPhone: null,
  orderSupportPhone: null,
  socialLinks: {},
  footerText: null,
  footerGames: [],
  paymentsEnabled: true,
  isPrimary: false,
  capabilities: NO_CAPABILITIES,
  deliveryEstimate: null,
  supportHours: null,
  region: { code: "MY", currency: "MYR", open: true, display: null },
  regions: ["MY"],
  company: null,
};

/**
 * ADR-071 PR1: consumed by the root layout and `SiteFooter`, so it
 * joins the `catalog` Data-Cache tag (60s interim TTL, purged on an
 * admin branding save by the PR2 webhook). The fallback keeps a
 * backend blip — or a backend-less CI build — from throwing.
 */
/** `region` reads another region than the request's (the sitemap lists each). */
export async function getBranding(region?: RegionCode): Promise<Branding> {
  const path = "/api/catalog/branding";
  return safeRead(
    "getBranding",
    async () => {
      const raw = await apiFetch<unknown>(path, { next: catalogCache, region });
      const wire = parseResponse(BrandingWireSchema, raw, "BrandingWire", path);
      const code = isRegionCode(wire.region?.code) ? wire.region.code : "MY";
      return {
        storeName: wire.store_name,
        canonicalOrigin: (wire.canonical_origin ?? SITE_URL).replace(/\/+$/, ""),
        description: wire.description,
        logoUrl: wire.logo_url,
        faviconUrl: wire.favicon_url ?? null,
        theme: wire.theme ?? DEFAULT_THEME_ID,
        supportEmail: wire.support_email,
        supportPhone: wire.support_phone,
        orderSupportPhone: wire.order_support_phone ?? null,
        socialLinks: wire.social_links ?? {},
        footerText: wire.footer_text,
        footerGames: wire.footer_games,
        paymentsEnabled: wire.payments_enabled ?? true,
        isPrimary: wire.is_primary ?? false,
        capabilities: wire.capabilities
          ? {
              membership: wire.capabilities.membership,
              joki: wire.capabilities.joki,
              nightMarket: wire.capabilities.night_market ?? false,
              priceList: wire.capabilities.price_list,
              checkId: wire.capabilities.check_id,
              partnership: wire.capabilities.partnership ?? false,
              pekanclip: wire.capabilities.pekanclip ?? false,
            }
          : NO_CAPABILITIES,
        deliveryEstimate: wire.delivery_estimate?.trim() || null,
        supportHours: wire.support_hours?.trim() || null,
        region: {
          code,
          currency: REGIONS[code].currency,
          open: wire.region?.open ?? true,
          display: wire.region?.display
            ? { savingsBadgeFrom: wire.region.display.savings_badge_from_money, spendPicks: wire.region.display.spend_picks_money, spendDefault: wire.region.display.spend_default_money }
            : null,
        },
        regions: (wire.regions ?? ["MY"]).filter(isRegionCode),
        company: wire.company?.name ? { name: wire.company.name, regNo: wire.company.reg_no, address: wire.company.address } : null,
      };
    },
    await brandingFallback(region),
  );
}

/**
 * A backend blip keeps the page's own region, closed: `/sg` never renders
 * Malaysia's chrome (ADR-154 2026-12-16 PR 7b addendum, point 3).
 */
async function brandingFallback(region?: RegionCode): Promise<Branding> {
  const code = region ?? (await requestRegion());
  return { ...BRANDING_FALLBACK, region: { code, currency: REGIONS[code].currency, open: code === "MY", display: null }, regions: [...new Set<RegionCode>(["MY", code])] };
}

export type LegalPage = "terms" | "privacy" | "about-us" | "refund-policy";

const LegalContentWireSchema = z.object({ content: z.string().nullable() });

/** Already sanitized + `{store_name}`-substituted server-side — safe to render as-is. */
export async function getLegalContent(page: LegalPage): Promise<string | null> {
  const path = `/api/catalog/legal/${page}`;
  return safeRead(
    `getLegalContent(${page})`,
    async () => {
      const raw = await apiFetch<unknown>(path, { next: catalogCache });
      const wire = parseResponse(LegalContentWireSchema, raw, "LegalContentWire", path);
      return wire.content;
    },
    null,
  );
}
