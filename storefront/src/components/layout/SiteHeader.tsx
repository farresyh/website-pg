"use client";

import RegionLink, { useRegionPathname } from "@/components/RegionLink";
import { useEffect, useState } from "react";
import { MagnifyingGlass } from "@phosphor-icons/react/dist/ssr";
import Logo from "@/components/ui/Logo";
import Button from "@/components/ui/Button";
import { useSearch } from "@/context/SearchContext";
import { useSiteConfig } from "@/context/SiteConfigContext";
import { isOpen, opensTonight } from "@/lib/night-market-display";

/**
 * No "Log In" and no "Account" anywhere — storefront is guest-checkout
 * only (ADR-011). The search input is always directly reachable: inline
 * in the header row on desktop, full-width row below it on mobile.
 *
 * The "Membership" nav item only appears when membership is actually
 * enabled for this storefront (ADR-061's dual kill-switch). ADR-071
 * PR1: `membershipEnabled` comes from `SiteConfigProvider` (resolved
 * once server-side), not a per-mount `listPlans()` fetch.
 *
 * The nav highlight follows the page (2026-10-16): "All Products" on the
 * home page and a game's order page, "Membership" and "Game ID Checker"
 * on their own pages, none elsewhere. It used to be fixed on "All Products".
 *
 * ADR-141 decisions 25 and 35 (item 187 PR 4a): where the brand has Night
 * Market, a "Night Market" link (a dot while it is open) and, on Friday from
 * 16:00 to 20:00 Malaysia, a strip above the header saying it opens tonight.
 * Both are decided from the visitor's clock after mount, so the server
 * render never disagrees.
 */
const NAV_LINK = "border-b-2 pb-0.5";
const NAV_ACTIVE = "border-primary text-primary-on-surface";
const NAV_IDLE = "border-transparent hover:text-primary-on-surface";
export default function SiteHeader() {
  const { query, setQuery } = useSearch();
  const { membershipEnabled, checkIdEnabled, jokiEnabled, nightMarketEnabled, branding } = useSiteConfig();
  const pathname = useRegionPathname();
  const [nightMarket, setNightMarket] = useState<{ open: boolean; tonight: boolean }>({ open: false, tonight: false });

  useEffect(() => {
    if (!nightMarketEnabled) return;
    const tick = () => {
      const now = new Date();
      setNightMarket({ open: isOpen(now), tonight: opensTonight(now) });
    };
    tick();
    const timer = setInterval(tick, 60_000);
    return () => clearInterval(timer);
  }, [nightMarketEnabled]);
  const productsActive = pathname === "/" || (pathname.startsWith("/order/") && !pathname.startsWith("/order/status"));

  function navClass(active: boolean): string {
    return `${NAV_LINK} ${active ? NAV_ACTIVE : NAV_IDLE}`;
  }

  return (
    <header className="sticky top-0 z-40 border-b-2 border-ink bg-surface">
      {nightMarketEnabled && nightMarket.tonight && (
        <RegionLink
          href="/night-market"
          className="block border-b-2 border-ink bg-nav px-4 py-1.5 text-center font-display text-xs font-bold uppercase tracking-wide text-on-nav"
        >
          Night Market opens tonight at 8 pm
        </RegionLink>
      )}
      <div className="mx-auto flex max-w-[1200px] items-center justify-between gap-4 px-4 py-3">
        <RegionLink href="/" className="flex shrink-0 items-center gap-2">
          <Logo maxHeight={48} maxWidth={180} src={branding.logoUrl} alt={branding.storeName} />
          <span className="font-display text-xl font-bold uppercase leading-none tracking-tight">{branding.storeName}</span>
        </RegionLink>

        <div className="hidden max-w-[420px] flex-1 items-center gap-2 rounded-full border-2 border-ink bg-surface-container-lowest px-4 py-2 focus-within:border-secondary lg:flex">
          <MagnifyingGlass size={16} className="shrink-0 text-outline" />
          <input
            type="text"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Search for games or products..."
            className="w-full bg-transparent text-sm text-on-surface placeholder:text-outline focus:outline-none"
          />
        </div>

        <nav className="hidden items-center gap-6 font-display text-[13px] font-bold uppercase tracking-wide text-on-surface-variant lg:flex">
          <RegionLink href="/#popular-picks" aria-current={productsActive ? "page" : undefined} className={navClass(productsActive)}>
            All Products
          </RegionLink>
          {jokiEnabled && (
            <RegionLink
              href="/joki"
              aria-current={pathname.startsWith("/joki") ? "page" : undefined}
              className={navClass(pathname.startsWith("/joki"))}
            >
              Joki Rank
            </RegionLink>
          )}
          {membershipEnabled && (
            <RegionLink
              href="/membership"
              aria-current={pathname.startsWith("/membership") ? "page" : undefined}
              className={navClass(pathname.startsWith("/membership"))}
            >
              Membership
            </RegionLink>
          )}
          {nightMarketEnabled && (
            <RegionLink
              href="/night-market"
              aria-current={pathname.startsWith("/night-market") ? "page" : undefined}
              className={`${navClass(pathname.startsWith("/night-market"))} relative`}
            >
              Night Market
              {nightMarket.open && (
                <span aria-label="Open now" className="absolute -right-2.5 -top-1 h-2 w-2 rounded-full bg-success ring-2 ring-surface" />
              )}
            </RegionLink>
          )}
          {checkIdEnabled && (
            <RegionLink
              href="/check-id"
              aria-current={pathname.startsWith("/check-id") ? "page" : undefined}
              className={navClass(pathname.startsWith("/check-id"))}
            >
              Game ID Checker
            </RegionLink>
          )}
        </nav>

        <Button href="/track-order" size="sm" variant="primary" className="shrink-0">
          Track Order
        </Button>
      </div>

      <div className="flex items-center gap-2 border-t-2 border-ink bg-surface-container-lowest px-4 py-2.5 lg:hidden">
        <MagnifyingGlass size={16} className="shrink-0 text-outline" />
        <input
          type="text"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Search for games or products..."
          className="w-full bg-transparent text-sm text-on-surface placeholder:text-outline focus:outline-none"
        />
      </div>
    </header>
  );
}
