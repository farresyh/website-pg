"use client";

import RegionLink, { useRegionPathname } from "@/components/RegionLink";
import { useEffect, useRef, useState } from "react";
import {
  ArrowCounterClockwise,
  Crown,
  FileText,
  House,
  IdentificationCard,
  Info,
  Moon,
  Receipt,
  ShieldCheck,
  Sparkle,
  SquaresFour,
  Sword,
  Tag,
  WhatsappLogo,
  X,
} from "@phosphor-icons/react/dist/ssr";
import { useSiteConfig } from "@/context/SiteConfigContext";
import { supportGreeting, withPrefill } from "@/lib/whatsapp";
import { isOpen } from "@/lib/night-market-display";
import {
  bottomNavModel,
  isCheckoutPath,
  isDrawerActive,
  isEntryActive,
  type DrawerGroup,
  type NavEntry,
  type NavEntryId,
} from "@/lib/bottom-nav";

/**
 * Floating pill bar (2026-09-18 redesign) with a raised centre **Menu**
 * that carries its own label and opens a three-column grid drawer
 * (ADR-123 2026-11-27 addendum; ADR-141 decisions 30–32). Which entries
 * show, and which is active, is `lib/bottom-nav.ts`; this file only draws.
 * Where the brand has Night Market the centre is a Night Market link, with
 * a dot while it is open, and Menu moves into the right pill (ADR-141
 * decisions 30 and 35, item 187 PR 4a).
 *
 * Every switch (`membershipEnabled`, `jokiEnabled`, `checkIdEnabled`,
 * `priceListEnabled`) and the support link (ADR-116 2026-11-26 addendum:
 * the CS number with a greeting naming the brand) come from
 * `SiteConfigProvider`, resolved once server-side (ADR-071 PR1 decision 5).
 */
const ICONS: Record<NavEntryId, typeof House> = {
  home: House,
  membership: Crown,
  "night-market": Moon,
  menu: SquaresFour,
  support: WhatsappLogo,
  "track-order": Receipt,
  joki: Sword,
  "check-id": IdentificationCard,
  "price-list": Tag,
  "about-us": Info,
  terms: FileText,
  "refund-policy": ArrowCounterClockwise,
  privacy: ShieldCheck,
};

export default function BottomNav() {
  const pathname = useRegionPathname();
  const { branding, membershipEnabled, nightMarketEnabled, supportHref, priceListEnabled, checkIdEnabled, jokiEnabled } = useSiteConfig();
  const [drawerOpen, setDrawerOpen] = useState(false);
  const dialogRef = useRef<HTMLDialogElement>(null);
  // Decided after mount from the visitor's clock, so the server render never disagrees.
  const [nightMarketOpen, setNightMarketOpen] = useState(false);

  useEffect(() => {
    if (!nightMarketEnabled) return;
    const tick = () => setNightMarketOpen(isOpen(new Date()));
    tick();
    const timer = setInterval(tick, 60_000);
    return () => clearInterval(timer);
  }, [nightMarketEnabled]);

  // A navigation from inside the drawer closes it.
  useEffect(() => {
    dialogRef.current?.close();
  }, [pathname]);

  if (isCheckoutPath(pathname)) return null;

  const model = bottomNavModel({
    membershipEnabled,
    nightMarketEnabled,
    supportHref: supportHref ? withPrefill(supportHref, supportGreeting(branding.storeName)) : null,
    jokiEnabled,
    checkIdEnabled,
    priceListEnabled,
  });
  const menuActive = drawerOpen || isDrawerActive(pathname, model);
  function openDrawer() {
    dialogRef.current?.showModal();
    setDrawerOpen(true);
  }

  return (
    <>
      <div className="fixed inset-x-0 bottom-0 z-50 pb-[calc(0.25rem+env(safe-area-inset-bottom))] lg:hidden">
        <div className="relative mx-4 flex items-stretch justify-center gap-3">
          <Pill entries={model.left} pathname={pathname} onMenu={openDrawer} menuActive={menuActive} />
          <Pill entries={model.right} pathname={pathname} onMenu={openDrawer} menuActive={menuActive} />

          {model.center ? (
            <RegionLink
              href={model.center.href}
              aria-current={isEntryActive(pathname, model.center) ? "page" : undefined}
              className={`absolute left-1/2 top-0 flex h-16 w-16 -translate-x-1/2 -translate-y-1/2 flex-col items-center justify-center gap-0.5 rounded-full border-2 border-ink text-on-primary neo transition-transform active:scale-95 ${
                isEntryActive(pathname, model.center) ? "bg-primary-container" : "bg-primary"
              }`}
            >
              <Moon size={20} weight="fill" />
              <span className="text-center font-display text-[8px] font-bold uppercase leading-[1.05] tracking-wide">
                Night
                <br />
                Market
              </span>
              {nightMarketOpen && (
                <span aria-label="Open now" className="absolute right-0.5 top-0.5 h-3 w-3 rounded-full border-2 border-ink bg-success" />
              )}
            </RegionLink>
          ) : (
            <button
              type="button"
              aria-haspopup="dialog"
              aria-expanded={drawerOpen}
              onClick={openDrawer}
              className={`absolute left-1/2 top-0 flex h-16 w-16 -translate-x-1/2 -translate-y-1/2 flex-col items-center justify-center gap-0.5 rounded-full border-2 border-ink text-on-primary neo transition-transform active:scale-95 ${
                menuActive ? "bg-primary-container" : "bg-primary"
              }`}
            >
              <SquaresFour size={22} weight="fill" />
              <span className="font-display text-[9.5px] font-bold uppercase leading-none tracking-wide">Menu</span>
            </button>
          )}
        </div>
      </div>

      <dialog
        ref={dialogRef}
        aria-labelledby="menu-drawer-title"
        onClose={() => setDrawerOpen(false)}
        onClick={(e) => {
          // A click on the backdrop (the dialog element itself) or on a
          // link closes it; a link to the current page changes no pathname.
          if (e.target === e.currentTarget || (e.target as HTMLElement).closest("a")) e.currentTarget.close();
        }}
        className="m-0 mt-auto backdrop:bg-scrim/60 w-full max-w-none rounded-t-2xl border-2 border-b-0 border-ink bg-surface p-0 text-on-surface lg:hidden"
      >
        <div className="px-5 pb-[calc(1.5rem+env(safe-area-inset-bottom))] pt-4">
          <div className="mb-1 flex items-center justify-between">
            <h2 id="menu-drawer-title" className="font-display text-base font-bold uppercase tracking-wide">
              {model.drawer[0].title}
            </h2>
            <button
              type="button"
              aria-label="Close"
              onClick={() => dialogRef.current?.close()}
              className="flex h-11 w-11 items-center justify-center rounded-full border-2 border-ink bg-surface-container-lowest"
            >
              <X size={18} weight="bold" />
            </button>
          </div>

          {/* The drawer's own title heads the first group (Menu), so only
              the groups after it carry a heading of their own. */}
          {model.drawer.map((group, i) => (
            <DrawerGrid key={group.title} group={group} pathname={pathname} showTitle={i > 0} />
          ))}
        </div>
      </dialog>
    </>
  );
}

// The pills are `nav` and their labels `on-nav` (ADR-113 2026-11-10 addendum);
// by default those are ink and `surface`.
function Pill({ entries, pathname, onMenu, menuActive }: { entries: NavEntry[]; pathname: string; onMenu: () => void; menuActive: boolean }) {
  return (
    <div className="flex flex-1 items-center justify-around rounded-full border-2 border-ink bg-nav px-1 neo-sm">
      {entries.map((entry) =>
        entry.id === "menu" ? (
          <button
            key={entry.id}
            type="button"
            aria-haspopup="dialog"
            aria-expanded={menuActive}
            onClick={onMenu}
            className={`${ITEM_CLASS} ${menuActive ? "text-on-nav" : "text-on-nav-muted"}`}
          >
            <SquaresFour size={19} weight={menuActive ? "fill" : "regular"} />
            {entry.label}
          </button>
        ) : entry.id === "membership" ? (
          <MembershipItem key={entry.id} entry={entry} active={isEntryActive(pathname, entry)} />
        ) : (
          <BarItem key={entry.id} entry={entry} active={isEntryActive(pathname, entry)} />
        ),
      )}
    </div>
  );
}

const ITEM_CLASS = "flex min-h-11 flex-1 flex-col items-center gap-0.5 py-2 font-display text-[9.5px] font-bold uppercase tracking-wide";

function BarItem({ entry, active }: { entry: NavEntry; active: boolean }) {
  const Icon = ICONS[entry.id];
  const className = `${ITEM_CLASS} ${active ? "text-on-nav" : "text-on-nav-muted"}`;
  const content = (
    <>
      <Icon size={19} weight={active ? "fill" : "regular"} />
      {entry.label}
    </>
  );

  return entry.external ? (
    <a href={entry.href} target="_blank" rel="noopener noreferrer" className={className}>
      {content}
    </a>
  ) : (
    <RegionLink href={entry.href} aria-current={active ? "page" : undefined} className={className}>
      {content}
    </RegionLink>
  );
}

/**
 * ADR-141 decision 32: the Membership tab stands out without a new name —
 * always coloured (a `primary` chip), a small sparkle badge, and one shine on load
 * (`.nav-shine`, off under `prefers-reduced-motion`). No continuous pulse.
 * `primary` alone can sit close to the pill's `nav` (2.6:1 on the default
 * preset, 1.3:1 on Cobalt dark), so the chip is ringed in `on-nav`, which
 * every preset already keeps legible on `nav` (the labels' own pair).
 */
function MembershipItem({ entry, active }: { entry: NavEntry; active: boolean }) {
  return (
    <RegionLink href={entry.href} aria-current={active ? "page" : undefined} className={`${ITEM_CLASS} text-on-nav`}>
      <span className="relative">
        <span className="nav-shine flex h-[19px] items-center rounded-full bg-primary px-2 text-on-primary ring-[1.5px] ring-on-nav">
          <Crown size={13} weight="fill" />
        </span>
        <span
          aria-hidden
          className="absolute -right-1.5 -top-1.5 flex h-3 w-3 items-center justify-center rounded-full border border-ink bg-surface text-primary-on-surface"
        >
          <Sparkle size={7} weight="fill" />
        </span>
      </span>
      {entry.label}
    </RegionLink>
  );
}

function DrawerGrid({ group, pathname, showTitle }: { group: DrawerGroup; pathname: string; showTitle: boolean }) {
  return (
    <section className="mt-3">
      {showTitle && (
        <h3 className="mb-2 font-display text-[11px] font-bold uppercase tracking-wide text-on-surface-variant">{group.title}</h3>
      )}
      <ul className="grid grid-cols-3 gap-2.5">
        {group.entries.map((entry) => {
          const Icon = ICONS[entry.id];
          const active = isEntryActive(pathname, entry);
          return (
            <li key={entry.id}>
              <RegionLink
                href={entry.href}
                aria-current={active ? "page" : undefined}
                className={`flex h-full min-h-[84px] flex-col items-center justify-center gap-1.5 rounded-md border-2 border-ink p-2 text-center font-display text-[11px] font-bold leading-tight neo-sm transition-transform active:translate-x-px active:translate-y-px ${
                  active ? "bg-primary-fixed text-on-primary-fixed" : "bg-surface-container-lowest text-on-surface"
                }`}
              >
                <Icon size={24} weight="fill" className={active ? undefined : "text-primary-on-surface"} />
                {entry.label}
              </RegionLink>
            </li>
          );
        })}
      </ul>
    </section>
  );
}
