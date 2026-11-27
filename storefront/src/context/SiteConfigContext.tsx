"use client";

import { createContext, useContext, type ReactNode } from "react";
import type { Branding } from "@/lib/branding";
import { supportChatHref } from "@/lib/whatsapp";

/**
 * ADR-071 PR1 decision 5 — storefront-wide config the chrome needs
 * (`SiteHeader`, `BottomNav`, `SiteFooter`), resolved once server-side
 * in the root layout and handed down, instead of `SiteHeader` and
 * `BottomNav` each firing their own `listPlans()` / `getBranding()`
 * from a `useEffect` on every navigation.
 *
 *  - `branding` — the admin Store Branding record.
 *  - `membershipEnabled` / `priceListEnabled` / `checkIdEnabled` /
 *    `jokiEnabled` / `nightMarketEnabled` — read from `branding.capabilities` (ADR-140 2026-11-22
 *    addendum 2), the one answer the backend gives; never inferred here.
 *  - `supportHref` — the support chat link every "contact support" entry
 *    point uses, on every brand (ADR-116 decision 6, 2026-11-26 addendum),
 *    or null when no number is configured. Never the WhatsApp social link.
 */
interface SiteConfigInput {
  branding: Branding;
}

interface SiteConfig {
  membershipEnabled: boolean;
  priceListEnabled: boolean;
  checkIdEnabled: boolean;
  jokiEnabled: boolean;
  nightMarketEnabled: boolean;
  branding: Branding;
  supportHref: string | null;
}

const SiteConfigContext = createContext<SiteConfig | null>(null);

export function SiteConfigProvider({
  value,
  children,
}: {
  value: SiteConfigInput;
  children: ReactNode;
}) {
  const { capabilities } = value.branding;
  const config: SiteConfig = {
    branding: value.branding,
    membershipEnabled: capabilities.membership,
    priceListEnabled: capabilities.priceList,
    checkIdEnabled: capabilities.checkId,
    jokiEnabled: capabilities.joki,
    nightMarketEnabled: capabilities.nightMarket,
    supportHref: supportChatHref(value.branding),
  };
  return <SiteConfigContext.Provider value={config}>{children}</SiteConfigContext.Provider>;
}

export function useSiteConfig(): SiteConfig {
  const ctx = useContext(SiteConfigContext);
  if (!ctx) throw new Error("useSiteConfig must be used within SiteConfigProvider");
  return ctx;
}
