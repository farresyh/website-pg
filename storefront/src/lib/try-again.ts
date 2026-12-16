import { isRegionCode, regionHref, type RegionCode } from "./region.ts";

/** The fields Try Again reads from a tracked order. */
export interface RetryOrder {
  region?: string;
  game: { slug: string } | null;
  package_id?: number | null;
  fulfilment_kind?: "uid" | "login";
  player_id: string;
  server_id: string | null;
}

/**
 * Try Again: the game page with the order's package and player filled in
 * (ADR-123 decision 5 and its 2026-12-14 addendum; ADR-022 2026-12-14 second
 * addendum, decision 10). A login order's identifier is never put in a URL
 * (ADR-125).
 */
export function tryAgainHref(order: RetryOrder): string | null {
  if (!order.game) return null;
  const params = new URLSearchParams();
  if (order.package_id) params.set("package", String(order.package_id));
  if (order.fulfilment_kind !== "login") {
    params.set("player_id", order.player_id);
    if (order.server_id) params.set("server_id", order.server_id);
  }
  const query = params.toString();
  return inOrderRegion(order, `/order/${order.game.slug}${query ? `?${query}` : ""}`);
}

/**
 * The order status page has no region prefix (ADR-154 2026-12-16 PR 7b
 * addendum, point 4): every link it builds is in the order's region, never the
 * URL's. A prefixed href passes through `RegionLink` unchanged.
 */
export function inOrderRegion(order: { region?: string }, href: string): string {
  const region: RegionCode = isRegionCode(order.region) ? order.region : "MY";
  return regionHref(href, region);
}
