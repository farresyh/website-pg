"use client";

import { useEffect, useMemo, useState } from "react";
import { jokiStops, rankAt } from "@/components/joki/JokiRankStepper";
import { ApiError } from "@/lib/api-client";
import { quoteJoki, type JokiCatalog, type JokiQuote, type JokiRank } from "@/lib/joki";

type Mode = "calculator" | "route";

export interface JokiPurchase {
  packageId: number;
  name: string;
  priceRm: number;
}

/**
 * The climb being bought on `/joki`: any two ranks priced by the backend
 * (`/api/joki/quote`), or a fixed route package. `purchase` is null until
 * there is a price; the price in it is for display, checkout prices the
 * climb again from `climbInput` (ORD-9).
 */
export function useJokiClimb(catalog: JokiCatalog) {
  const { tiers, routes } = catalog;
  const sellableRoutes = routes.filter((r) => !r.is_quotation);

  const [mode, setMode] = useState<Mode>("calculator");
  // Start where most customers are, like the reference calculators: the
  // second-highest divisional tier's lowest division, one step to go.
  // The price shows at once.
  const fromStops = jokiStops(tiers, true);
  const toStops = jokiStops(tiers, false);
  const divisional = tiers.filter((t) => t.kind === "divisional");
  const startTier = divisional[Math.max(0, divisional.length - 2)];
  const startIndex = Math.max(0, fromStops.findIndex((s) => s.tier.id === startTier?.id));
  const [from, setFromRaw] = useState<JokiRank | null>(() => (fromStops[startIndex] ? rankAt(fromStops[startIndex]) : null));
  const [to, setTo] = useState<JokiRank | null>(() => (toStops[startIndex + 1] ? rankAt(toStops[startIndex + 1]) : null));

  // Where a rank sits on the target's ladder (Grading = the first Mythic band).
  function toIndexOf(rank: JokiRank): number {
    return toStops.findIndex((s) => s.tier.id === rank.tier_id && (rank.stars === null || s.division === rank.division));
  }
  // The target never sits below the start; moving the start up pushes it along.
  const targetMinStop = from ? Math.max(0, toIndexOf(from)) : 0;
  function setFrom(rank: JokiRank) {
    setFromRaw(rank);
    const startAt = toIndexOf(rank);
    if (to && startAt >= 0 && toIndexOf(to) < startAt) {
      const next = toStops[rank.stars === null ? startAt : startAt + 1] ?? toStops[startAt];
      if (next) setTo(rankAt(next));
    }
  }
  const [isExpress, setIsExpress] = useState(false);
  const [routeId, setRouteId] = useState<number | null>(null);
  const selectedRoute = sellableRoutes.find((r) => r.package_id === routeId) ?? null;

  const quoteKey = mode === "calculator" && from && to ? JSON.stringify([from, to, isExpress]) : null;
  const [quoteState, setQuoteState] = useState<{ key: string; quote: JokiQuote | null; error: string | null } | null>(null);
  const quote = quoteState && quoteState.key === quoteKey ? quoteState.quote : null;
  const quoteError = quoteState && quoteState.key === quoteKey ? quoteState.error : null;

  useEffect(() => {
    if (!quoteKey || !from || !to) return;
    let cancelled = false;
    const timer = setTimeout(() => {
      quoteJoki(catalog.calculator_package_id, { from, to, is_express: isExpress })
        .then((q) => !cancelled && setQuoteState({ key: quoteKey, quote: q, error: null }))
        .catch((err: unknown) => {
          if (!cancelled) setQuoteState({ key: quoteKey, quote: null, error: err instanceof ApiError ? err.message : "Couldn't price this climb. Please try again." });
        });
    }, 250);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [quoteKey, from, to, isExpress, catalog.calculator_package_id]);

  // What is being bought: the calculator package with its climb, or a route package.
  const purchase: JokiPurchase | null =
    mode === "route"
      ? selectedRoute && selectedRoute.price_rm !== null
        ? { packageId: selectedRoute.package_id, name: selectedRoute.name, priceRm: selectedRoute.price_rm }
        : null
      : quote
        ? { packageId: catalog.calculator_package_id, name: `${quote.from.label} → ${quote.to.label}${quote.is_express ? " (Express)" : ""}`, priceRm: quote.total_rm }
        : null;

  // The ranks every backend call takes with the calculator package; null for
  // a route. Memoized: the totals preview refetches when it changes.
  const climbInput = useMemo(
    () => (mode === "calculator" && from && to ? { from, to, is_express: isExpress } : null),
    [mode, from, to, isExpress],
  );

  return { mode, setMode, from, setFrom, to, setTo, targetMinStop, isExpress, setIsExpress, sellableRoutes, routeId, setRouteId, quote, quoteError, purchase, climbInput };
}
