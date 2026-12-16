import { memo, useState } from "react";
import { CaretDown } from "@phosphor-icons/react/dist/ssr";
import type { GamePackage } from "@/lib/catalog";
import { calculateSavings, formatSavingsBadge } from "@/lib/membership-savings";
import { DISPLAY_TIME_ZONE } from "@/lib/display-time";
import type { Money } from "@/lib/money";
import { useRegion } from "@/components/RegionLink";

interface PackageGridProps {
  packages: GamePackage[];
  selectedId: number | null;
  onSelect: (id: number) => void;
  /** 2026-09-20: a member's remaining monthly quota, shown as a strip, in this
   * region's currency only (`applicableQuota()`, ADR-154 PR 7b addendum point 13).
   * Since ADR-027's 2026-12-07 addendum the catalog's `memberPrice`
   * already stops at it, so a card never needs its own quota note. */
  quotaRemaining?: Money | null;
  quotaResetsAt?: string | null;
  /** A membership held in another region ("Your membership is for Malaysia"): standard prices here. */
  membershipElsewhere?: string | null;
}

// A popular game can have 60+ packages. Show a first screen, then a
// "Show all" toggle — no scroll marathon to reach the payment step or
// the sticky Review & Pay bar (ADR-071 PR3). The selected package is
// always kept visible even if it sits past the cut-off.
const COLLAPSED_COUNT = 12;

/**
 * `memo` (ADR-071 PR2): up to ~60 package buttons. OrderForm re-renders
 * on every keystroke in Player ID / the Review Modal's contact fields;
 * its props here (`packages`, `selectedId`, the stable `setState`
 * `onSelect`) don't change with any of that, so the grid should sit
 * still. Targets INP < 200ms on a package tap.
 */
type TabType = "all" | "direct" | "pass";

function PackageGrid({ packages, selectedId, onSelect, quotaRemaining = null, quotaResetsAt = null, membershipElsewhere = null }: PackageGridProps) {
  const badgeFrom = useRegion().display?.savingsBadgeFrom ?? null;
  const [activeTab, setActiveTab] = useState<TabType>("all");
  const [expanded, setExpanded] = useState(false);

  const hasPassPackages = packages.some((p) => p.hasCatalogCode || /pass|bundle|membership/i.test(p.name));
  const hasDirectPackages = packages.some((p) => p.hasDenomination || (!p.hasCatalogCode && !/pass|bundle|membership/i.test(p.name)));

  const filteredPackages = packages.filter((pkg) => {
    const isPass = pkg.hasCatalogCode || /pass|bundle|membership/i.test(pkg.name);
    if (activeTab === "pass") return isPass;
    if (activeTab === "direct") return !isPass;
    return true;
  });

  const collapsible = filteredPackages.length > COLLAPSED_COUNT + 3;
  // ADR-120 decision 8: every package stays in the HTML — collapsed ones
  // are hidden with CSS, not sliced out — so a crawler that reads the raw
  // page (AI bots don't run JS) still sees the full price list.
  const isCollapsed = (pkg: GamePackage, index: number) =>
    collapsible && !expanded && index >= COLLAPSED_COUNT && pkg.id !== selectedId;
  const hiddenCount = filteredPackages.filter(isCollapsed).length;

  const tabs: { id: TabType; label: string; count: number }[] = [
    { id: "all", label: "All", count: packages.length },
    ...(hasDirectPackages
      ? [{ id: "direct" as const, label: "Direct Top Up", count: packages.filter((p) => !(p.hasCatalogCode || /pass|bundle|membership/i.test(p.name))).length }]
      : []),
    ...(hasPassPackages
      ? [{ id: "pass" as const, label: "Pass", count: packages.filter((p) => p.hasCatalogCode || /pass|bundle|membership/i.test(p.name)).length }]
      : []),
  ];

  return (
    <div>
      {membershipElsewhere != null && (
        <p className="mb-3 text-[12px] text-on-surface-variant">
          Your membership is for {membershipElsewhere}, so standard prices apply here.
        </p>
      )}
      {quotaRemaining != null && (
        <p className="mb-3 rounded-md border-2 border-ink bg-secondary-fixed-dim px-3 py-2 font-display text-[12px] font-bold uppercase tracking-wide text-on-secondary-fixed-dim">
          Member quota left this cycle: {quotaRemaining.display}
        </p>
      )}
      {quotaRemaining != null && quotaRemaining.minor <= 0 && (
        <p className="-mt-1 mb-3 text-[12px] text-on-surface-variant">
          Member quota used up — standard prices apply
          {quotaResetsAt
            ? ` · resets ${new Date(quotaResetsAt).toLocaleDateString("en-MY", { day: "numeric", month: "short", timeZone: DISPLAY_TIME_ZONE })}`
            : ""}
        </p>
      )}
      {tabs.length > 2 && (
        <div className="mb-4 flex flex-wrap gap-2">
          {tabs.map((tab) => {
            const active = activeTab === tab.id;
            return (
              <button
                key={tab.id}
                type="button"
                onClick={() => {
                  setActiveTab(tab.id);
                  setExpanded(false);
                }}
                className={`min-h-9 rounded-md border-2 px-3 py-1 font-display text-[12px] font-bold uppercase tracking-wide transition-all ${
                  active
                    ? "border-primary bg-primary text-on-primary neo-sm"
                    : "border-ink bg-surface-container-lowest text-on-surface hover:bg-surface-container-low"
                }`}
              >
                {tab.label} <span className="opacity-75">({tab.count})</span>
              </button>
            );
          })}
        </div>
      )}

      <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-3">
        {filteredPackages.map((pkg, index) => {
          const selected = pkg.id === selectedId;
          // ADR-027's 2026-08-29 addendum, decisions 9/21: a display-only
          // savings figure — the actual charged price is always computed
          // server-side (this codebase's own money-never-trusted-from-
          // client rule); this number never feeds a checkout request.
          // 2026-09-20 addendum: "Rule of 100" — below RM100 (in the region's
          // currency, converted by the backend) the % digit reads bigger.
          const savings = pkg.memberPrice != null ? calculateSavings(pkg.price, pkg.memberPrice) : null;
          const savingsLabel = savings ? formatSavingsBadge(pkg.price, savings, badgeFrom) : null;

          // Bug fix, 2026-08-30: `memberPrice` used to be shown as the
          // card's main price even for a non-member/anchor request — the
          // exact mismatch the founder caught live (card showed RM1.00,
          // Order Summary correctly charged RM1.05). Only a real,
          // authenticated member (`memberPricePersonalized`) actually
          // pays `memberPrice`; everyone else must see the standard
          // price as the primary number, with the member price shown
          // only as a comparison/upsell line — never swapped in.
          const isMemberPrice = pkg.memberPricePersonalized === true;

          return (
            <button
              key={pkg.id}
              type="button"
              onClick={() => onSelect(pkg.id)}
              aria-pressed={selected}
              className={`relative ${isCollapsed(pkg, index) ? "hidden" : "flex"} min-h-11 flex-col items-start gap-1 rounded-md border-2 p-3 text-left transition-all ${
                selected
                  ? "border-primary bg-primary-fixed neo"
                  : "border-ink bg-surface-container-lowest neo-hover hover:bg-surface-container-low"
              }`}
            >
              {savingsLabel != null && (
                <span className="absolute -top-2.5 right-2 rounded-full border border-ink bg-tertiary px-1.5 py-0.5 font-display text-[10px] font-bold uppercase text-on-tertiary">
                  {isMemberPrice ? `Save ${savingsLabel}` : `Member −${savingsLabel}`}
                </span>
              )}
              <span className="font-display text-[13px] font-bold">{pkg.name}</span>
              {isMemberPrice && pkg.memberPrice != null ? (
                <span className="flex items-baseline gap-1.5">
                  <span className="font-mono text-[15px] font-bold text-primary-on-surface">{pkg.memberPrice.display}</span>
                  <span className="font-mono text-[11px] text-on-surface-variant line-through">
                    {pkg.price.display}
                  </span>
                </span>
              ) : (
                <span className="font-mono text-[15px] font-bold">{pkg.price.display}</span>
              )}
              {!isMemberPrice && pkg.memberPrice != null && (
                <span className="font-mono text-[11px] font-semibold text-primary-on-surface">
                  Member: {pkg.memberPrice.display}
                </span>
              )}
            </button>
          );
        })}
      </div>

      {collapsible && (
        <button
          type="button"
          onClick={() => setExpanded((v) => !v)}
          className="mt-3 flex w-full items-center justify-center gap-1.5 rounded-md border-2 border-ink bg-surface-container-lowest py-2.5 font-display text-[12px] font-bold uppercase tracking-wide neo-sm hover:bg-surface-container-low"
        >
          {expanded ? "Show fewer" : `Show all ${filteredPackages.length} packages`}
          <CaretDown size={13} weight="bold" className={expanded ? "rotate-180 transition-transform" : "transition-transform"} />
        </button>
      )}
      {collapsible && !expanded && hiddenCount > 0 && (
        <p className="sr-only">{hiddenCount} more packages hidden</p>
      )}
    </div>
  );
}

export default memo(PackageGrid);
