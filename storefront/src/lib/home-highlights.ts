/**
 * ADR-140 2026-11-22 addendum (2): the home page's promises (the hero's trust
 * line, the Popular Picks note and the "Why Choose" cards), chosen from what this brand really offers
 * and the facts set in Settings → Platform. These used to be hardcoded for the
 * primary brand, so an affiliate's home page promised Membership it does not
 * have, and every brand promised "within 3 minutes" for every item and 24/7 support. Pure, so the choice is
 * tested per kind of brand (`home-highlights.test.ts`). Dependency-free on
 * purpose, like seo-meta.ts.
 */

export interface HighlightFacts {
  capabilities: { membership: boolean };
  /** Settings → Platform, e.g. "Average delivery: 1–5 minutes". Null: say no number. */
  deliveryEstimate: string | null;
  /** Settings → Platform, e.g. "11am – 2am daily". Null: name no hours. */
  supportHours: string | null;
  /** Games this brand lists (`listGames()`), each region counted once. */
  gameCount: number;
}

export type HighlightKind = "speed" | "payment" | "membership" | "range" | "support";

export interface Highlight {
  kind: HighlightKind;
  title: string;
  description: string;
}

/** The hero's short trust line. */
export function heroTrustItems({ deliveryEstimate, supportHours }: HighlightFacts): string[] {
  return [
    deliveryEstimate ?? "Automatic Delivery",
    "Secure Online Payments",
    supportHours ? `WhatsApp Support ${supportHours}` : "WhatsApp Support",
  ];
}

/** The line under Popular Picks. "Most": a login or manual game is done by hand (its own delivery text says so). */
export function popularPicksNote({ deliveryEstimate }: Pick<HighlightFacts, "deliveryEstimate">): string {
  const note = "Most top-ups are delivered automatically after payment";
  return deliveryEstimate ? `${note} · ${deliveryEstimate}` : note;
}

/** The four "Why Choose" cards. The third is Membership only where the brand sells it. */
export function whyChooseReasons({ capabilities, deliveryEstimate, supportHours, gameCount }: HighlightFacts): Highlight[] {
  return [
    {
      kind: "speed",
      title: "Fast Process",
      description: deliveryEstimate ?? "Automatic top-up right after payment",
    },
    { kind: "payment", title: "Secure Payment", description: "Transactions protected with SSL encryption" },
    capabilities.membership
      ? {
          kind: "membership",
          title: "Cheaper With Membership",
          // Not "all games": member pricing is per game (`member_pricing_enabled`).
          description: "Subscribe for member prices on every game that shows one, with no hidden fees.",
        }
      : {
          kind: "range",
          title: "Wide Game Selection",
          description: gameCount > 0 ? `${gameCount} games and regions in one place` : "Popular games and regions in one place",
        },
    {
      kind: "support",
      title: "Customer Support",
      description: supportHours ? `Friendly support on WhatsApp, ${supportHours}` : "Friendly support on WhatsApp",
    },
  ];
}
