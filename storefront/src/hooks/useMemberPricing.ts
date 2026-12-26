"use client";

import { useEffect, useState } from "react";
import { useRegion } from "@/components/RegionLink";
import { useMembershipToken } from "@/hooks/useMembershipToken";
import { getGamePackages, type GamePackage } from "@/lib/catalog";
import { getMe, memberQuotaView } from "@/lib/membership";
import type { Money } from "@/lib/money";

/** What the order form knows about a verified member. */
export interface MemberSession {
  /** Null for a verified email with no paid membership. */
  tierName: string | null;
  email: string | null;
  /** This region's quota only (ADR-154 PR 7b addendum, point 13). */
  quotaRemaining: Money | null;
  membershipElsewhere: string | null;
  quotaResetsAt: string | null;
}

/** The page's first render, as MemberAwareOrderForm resolved it; null for a guest. */
interface MemberPricingInput {
  slug: string;
  anonymousPackages: GamePackage[];
  memberPackages: GamePackage[] | null;
  memberSession: MemberSession | null;
  ssrMembershipToken: string | null;
}

/**
 * The prices and the member details that belong to whoever is signed in right
 * now: a guest gets the anonymous packages and nulls. Follows a sign-in or a
 * sign-out while the page is open. Display only: checkout prices the order
 * on the server from the token (ORD-9).
 */
export function useMemberPricing({ slug, anonymousPackages, memberPackages, memberSession, ssrMembershipToken }: MemberPricingInput) {
  const region = useRegion();
  const membershipToken = useMembershipToken();

  // ADR-055 (bug fix, 2026-08-30) + ADR-071 PR2b: `anonymousPackages` is
  // the anonymous "best tier" anchor; a member sees their own tier's
  // price. Seeded from what `MemberAwareOrderForm` already resolved for
  // the SSR cookie token (`memberPackages` / `memberSession`), so a
  // member who verified before shopping pays no client round trip.
  // Keyed by token/slug so a stale value never lingers when either
  // changes.
  const [personalized, setPersonalized] = useState<{ token: string; slug: string; packages: GamePackage[] } | null>(
    ssrMembershipToken && memberPackages
      ? { token: ssrMembershipToken, slug, packages: memberPackages }
      : null,
  );
  const packages =
    personalized && personalized.token === membershipToken && personalized.slug === slug
      ? personalized.packages
      : anonymousPackages;

  // ADR-055 decision 2/6: the visitor's own tier (+ ADR-068 decision 16:
  // their verified email, which the checkout contact field is bound to).
  const [session, setSession] = useState<(MemberSession & { token: string }) | null>(
    ssrMembershipToken
      ? {
          token: ssrMembershipToken,
          tierName: memberSession?.tierName ?? null,
          email: memberSession?.email ?? null,
          quotaRemaining: memberSession?.quotaRemaining ?? null,
          membershipElsewhere: memberSession?.membershipElsewhere ?? null,
          quotaResetsAt: memberSession?.quotaResetsAt ?? null,
        }
      : null,
  );
  const activeSession = session && session.token === membershipToken ? session : null;

  useEffect(() => {
    if (!membershipToken) return;
    // The server already resolved this exact token in the RSC pass
    // (MemberAwareOrderForm) — nothing to re-fetch. This effect now only
    // fires when the live cookie token has diverged from the SSR one
    // (the visitor signed in or out *while on this page*).
    if (membershipToken === ssrMembershipToken) return;

    let cancelled = false;
    getGamePackages(slug, membershipToken)
      .then((fetched) => {
        if (!cancelled) setPersonalized({ token: membershipToken, slug, packages: fetched });
      })
      .catch(() => {
        // Personalization is a display nicety, not the checkout path
        // (ORD-9) — a failed re-fetch just leaves the anonymous anchor
        // pricing on screen rather than breaking the order flow.
      });
    getMe(membershipToken)
      .then((me) => {
        if (!cancelled) {
          setSession({
            token: membershipToken,
            tierName: me.membership?.tierName ?? null,
            email: me.email,
            ...memberQuotaView(me.membership, region.code),
            quotaResetsAt: me.membership?.quotaResetsAt ?? null,
          });
        }
      })
      .catch(() => {
        if (!cancelled) setSession({ token: membershipToken, tierName: null, email: null, quotaRemaining: null, membershipElsewhere: null, quotaResetsAt: null });
      });
    return () => {
      cancelled = true;
    };
  }, [membershipToken, slug, ssrMembershipToken]);

  return {
    membershipToken,
    packages,
    tierName: activeSession?.tierName ?? null,
    email: activeSession?.email ?? null,
    quotaRemaining: activeSession?.quotaRemaining ?? null,
    quotaResetsAt: activeSession?.quotaResetsAt ?? null,
    membershipElsewhere: activeSession?.membershipElsewhere ?? null,
  };
}
