/**
 * ADR-140 2026-12-17 addendum (2), decision 3: whether a page exists for this
 * brand in this region, decided in `proxy.ts` so a missing page is a real 404.
 * A page's own `notFound()` cannot send one in Next 16: the root `loading.tsx`
 * has already started streaming a 200. The answers are the backend's
 * (`/api/catalog/storefront-status`), the same ones each page reads, and each
 * page keeps its own `notFound()` as a second layer.
 */
export interface ServedList {
  games: string[];
  check_id: string[];
  capabilities: {
    membership: boolean;
    joki: boolean;
    night_market: boolean;
    price_list: boolean;
    check_id: boolean;
    /** Absent from an older backend: not served. */
    partnership?: boolean;
  };
}

const CAPABILITY_PAGES: Record<string, keyof ServedList["capabilities"]> = {
  "/membership": "membership",
  "/joki": "joki",
  "/night-market": "night_market",
  "/price-list": "price_list",
  "/check-id": "check_id",
  "/partnership": "partnership",
};

const ORDER = /^\/order\/([^/]+)\/?$/;
const CHECK_ID = /^\/check-id\/([^/]+)\/?$/;

/** False only when the list says the page is not served; any path it does not govern is served. */
export function isServedPath(rest: string, served: ServedList): boolean {
  const path = rest.length > 1 ? rest.replace(/\/$/, "") : rest;

  const capability = CAPABILITY_PAGES[path];
  if (capability) return served.capabilities[capability] === true;

  const order = ORDER.exec(path);
  // `/order/status/...` is the order status page, not a game.
  if (order && order[1] !== "status") return served.games.includes(decodeURIComponent(order[1]));

  const checkId = CHECK_ID.exec(path);
  if (checkId) return served.capabilities.check_id === true && served.check_id.includes(decodeURIComponent(checkId[1]));

  return true;
}

/** The API answer, or null when it is not one (the proxy then serves the page). */
export function parseServedList(body: unknown): ServedList | null {
  const served = (body as { served?: unknown } | null)?.served as Partial<ServedList> | undefined;
  if (!served || !Array.isArray(served.games) || !Array.isArray(served.check_id) || typeof served.capabilities !== "object" || served.capabilities === null) {
    return null;
  }

  return served as ServedList;
}
