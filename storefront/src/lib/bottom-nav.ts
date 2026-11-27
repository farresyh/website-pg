/**
 * The mobile bottom bar and its Menu drawer, as data (ADR-123 2026-11-27
 * addendum; ADR-141 decisions 30–31). `BottomNav` only renders this, so
 * which entries show for which brand, and which one is active, is tested
 * here rather than read off JSX.
 *
 * Bar: [Home, Membership?] · centre Menu · [Support]. Track Order left the
 * bar for the drawer (it is also the header's primary button). Membership
 * shows only where the brand has it (ADR-055's dual switch; an affiliate
 * never has it), which is what separates an owned brand's bar from a
 * third-party one.
 *
 * ADR-141 decision 30 (item 187 PR 4a): where the brand has Night Market,
 * the centre is Night Market and Menu moves into the right pill, before
 * Support: Home · Membership · [Night Market] · Menu · Support.
 */

export type NavEntryId =
  | "home"
  | "membership"
  | "night-market"
  | "menu"
  | "support"
  | "track-order"
  | "joki"
  | "check-id"
  | "price-list"
  | "about-us"
  | "terms"
  | "refund-policy"
  | "privacy";

export interface NavEntry {
  id: NavEntryId;
  href: string;
  label: string;
  external?: boolean;
}

export interface DrawerGroup {
  title: string;
  entries: NavEntry[];
}

export interface BottomNavInput {
  membershipEnabled: boolean;
  nightMarketEnabled: boolean;
  /** The prefilled support chat link, or null when no support number is set. */
  supportHref: string | null;
  jokiEnabled: boolean;
  checkIdEnabled: boolean;
  priceListEnabled: boolean;
}

export interface BottomNavModel {
  /** The raised centre button: Night Market, or null for the Menu button. */
  center: NavEntry | null;
  left: NavEntry[];
  right: NavEntry[];
  drawer: DrawerGroup[];
}

const HOME: NavEntry = { id: "home", href: "/", label: "Home" };
const MEMBERSHIP: NavEntry = { id: "membership", href: "/membership", label: "Membership" };
const TRACK_ORDER: NavEntry = { id: "track-order", href: "/track-order", label: "Track Order" };
const NIGHT_MARKET: NavEntry = { id: "night-market", href: "/night-market", label: "Night Market" };
/** Opens the drawer; drawn as a button, never followed as a link. */
export const MENU: NavEntry = { id: "menu", href: "#menu", label: "Menu" };

const INFO: NavEntry[] = [
  { id: "about-us", href: "/about-us", label: "About Us" },
  { id: "terms", href: "/terms", label: "Terms" },
  { id: "refund-policy", href: "/refund-policy", label: "Refund Policy" },
  { id: "privacy", href: "/privacy", label: "Privacy" },
];

export function bottomNavModel(input: BottomNavInput): BottomNavModel {
  const menu: NavEntry[] = [
    TRACK_ORDER,
    ...(input.jokiEnabled ? [{ id: "joki", href: "/joki", label: "Joki Rank" } as const] : []),
    ...(input.checkIdEnabled ? [{ id: "check-id", href: "/check-id", label: "Game ID Checker" } as const] : []),
    ...(input.priceListEnabled ? [{ id: "price-list", href: "/price-list", label: "Price List" } as const] : []),
  ];

  const support: NavEntry[] = input.supportHref
    ? [{ id: "support", href: input.supportHref, label: "Support", external: true }]
    : [];

  return {
    center: input.nightMarketEnabled ? NIGHT_MARKET : null,
    left: input.membershipEnabled ? [HOME, MEMBERSHIP] : [HOME],
    // Without a support number the right pill would be empty; Track Order
    // keeps it balanced (it stays in the drawer too).
    right: input.nightMarketEnabled ? [MENU, ...support] : support.length > 0 ? support : [TRACK_ORDER],
    drawer: [
      { title: "Menu", entries: menu },
      { title: "Info", entries: INFO },
    ],
  };
}

/** Whether `entry` is the page being shown. An order's status page counts as Track Order. */
export function isEntryActive(pathname: string, entry: NavEntry): boolean {
  if (entry.external || entry.id === "menu") return false;
  if (entry.href === "/") return pathname === "/";
  if (entry.id === "track-order") return pathname.startsWith("/track-order") || pathname.startsWith("/order/status");
  return pathname.startsWith(entry.href);
}

/** The centre Menu button reads active while any drawer entry is the current page. */
export function isDrawerActive(pathname: string, model: BottomNavModel): boolean {
  return model.drawer.some((group) => group.entries.some((entry) => isEntryActive(pathname, entry)));
}

/**
 * A game's order page (not its status page) and `/joki` are focused
 * checkouts with their own sticky "Review & Pay" bar in this slot
 * (ADR-071 PR3, ADR-126 PR 5), so the bottom bar hides there.
 */
export function isCheckoutPath(pathname: string): boolean {
  return (pathname.startsWith("/order/") && !pathname.startsWith("/order/status")) || pathname === "/joki";
}
