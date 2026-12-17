import { vendorCalls, type OrderKind, type TrackEvent, type VendorCall } from "./adapters.ts";
import { claimPurchase, markCheckout, type CheckoutMarker } from "./markers.ts";
import type { VendorKey } from "./vendors.ts";
import { buildTrackingContext, type TrackingContextBody } from "./context.ts";

/**
 * ADR-151 decision 2: the browser side of tracking. Components call
 * `track()`; nothing outside `lib/tracking` touches `gtag`, `fbq` or `ttq`
 * (`tracking-boundary.test.ts`).
 *
 * The vendors are loaded here from the brand's IDs (`<Tracking>`), with
 * each ID passed as a value: never spliced into script text. That closes
 * the gap `@next/third-parties` had (`gtag('config', '${gaId}')`).
 * Events fired before `<Tracking>` has configured the vendors wait in a
 * short queue, so a child's mount effect can't lose `view_item`.
 */

export interface TrackingIds {
  ga4: string | null;
  meta: string | null;
  tiktok: string | null;
  /** Only ever present for an owned brand: the backend decides (ADR-151 decision 15). */
  clarity: string | null;
}

type Gtag = (...args: unknown[]) => void;
interface TtqLike {
  track: (...args: unknown[]) => void;
  page: () => void;
}
declare global {
  interface Window {
    dataLayer?: unknown[];
    gtag?: Gtag;
    fbq?: ((...args: unknown[]) => void) & Record<string, unknown>;
    _fbq?: unknown;
    ttq?: TtqLike & Record<string, unknown>;
    clarity?: ((...args: unknown[]) => void) & { q?: unknown[] };
    TiktokAnalyticsObject?: string;
  }
}

const enabled = new Set<VendorKey>();
let configured = false;
let skipGa4Purchase = false;
const queue: TrackEvent[] = [];
const QUEUE_CAP = 50;

function addScript(src: string): void {
  const el = document.createElement("script");
  el.async = true;
  el.src = src;
  document.head.appendChild(el);
}

function loadGa4(id: string, region: string | undefined): void {
  window.dataLayer = window.dataLayer ?? [];
  if (!window.gtag) {
    window.gtag = function gtag() {
      // gtag reads `arguments`, not an array: this is Google's own stub.
      // eslint-disable-next-line prefer-rest-params
      window.dataLayer!.push(arguments);
    };
  }
  window.gtag("js", new Date());
  // ADR-140 2026-12-17 addendum (2), decision 9: every GA4 event carries the
  // storefront region (a custom dimension the founder registers in GA4).
  if (region) window.gtag("set", { region });
  window.gtag("config", id);
  addScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(id)}`);
}

/** Meta's base code, as a function. The first PageView comes from `<Tracking>`. */
function loadMeta(id: string): void {
  if (!window.fbq) {
    const n = function (...args: unknown[]) {
      const self = n as unknown as { callMethod?: (...a: unknown[]) => void; queue: unknown[] };
      if (self.callMethod) self.callMethod(...args);
      else self.queue.push(args);
    } as unknown as NonNullable<Window["fbq"]>;
    Object.assign(n, { push: n, loaded: true, version: "2.0", queue: [] });
    window.fbq = n;
    if (!window._fbq) window._fbq = n;
    addScript("https://connect.facebook.net/en_US/fbevents.js");
  }
  window.fbq("init", id);
}

/** TikTok's base code, as a function. The first page() comes from `<Tracking>`. */
function loadTikTok(id: string): void {
  if (!window.ttq) {
    window.TiktokAnalyticsObject = "ttq";
    const ttq = [] as unknown as TtqLike & Record<string, unknown> & unknown[];
    const methods = ["page", "track", "identify", "instances", "debug", "on", "off", "once", "ready", "alias", "group", "enableCookie", "disableCookie", "holdConsent", "revokeConsent", "grantConsent"];
    const defer = (target: Record<string, unknown> & unknown[], method: string) => {
      target[method] = (...args: unknown[]) => {
        target.push([method, ...args]);
      };
    };
    methods.forEach((m) => defer(ttq, m));
    // The same shape TikTok's snippet leaves behind (events.js reads it).
    Object.assign(ttq, {
      methods,
      setAndDefer: defer,
      instance: (key: string) => {
        const inst = ((ttq as unknown as { _i: Record<string, unknown[]> })._i[key] ?? []) as Record<string, unknown> & unknown[];
        methods.forEach((m) => defer(inst, m));
        return inst;
      },
      _i: {} as Record<string, unknown>,
      _t: {} as Record<string, number>,
      _o: {} as Record<string, unknown>,
    });
    window.ttq = ttq;
  }
  const ttq = window.ttq as unknown as { _i: Record<string, unknown[]>; _t: Record<string, number>; _o: Record<string, unknown> };
  const src = "https://analytics.tiktok.com/i18n/pixel/events.js";
  ttq._i[id] = [];
  (ttq._i[id] as unknown as Record<string, string>)._u = src;
  ttq._t[id] = Date.now();
  ttq._o[id] = {};
  addScript(`${src}?sdkid=${encodeURIComponent(id)}&lib=ttq`);
}

/** Clarity's tag, as a function. Masking is Balanced (the project default): every input is masked; PII shown as text carries `data-clarity-mask`. */
function loadClarity(id: string): void {
  if (!window.clarity) {
    const c = function (...args: unknown[]) {
      (c.q = c.q ?? []).push(args);
    } as NonNullable<Window["clarity"]>;
    window.clarity = c;
  }
  addScript(`https://www.clarity.ms/tag/${encodeURIComponent(id)}`);
}

function run(call: VendorCall): void {
  try {
    if (call.method === "gtag") window.gtag?.(...call.args);
    else if (call.method === "fbq") window.fbq?.(...call.args);
    else if (call.method === "ttq.track") window.ttq?.track(...call.args);
    else if (call.method === "clarity") window.clarity?.(...call.args);
    else window.ttq?.page();
  } catch {
    // A vendor script throwing must never break checkout.
  }
}

function dispatch(event: TrackEvent): void {
  vendorCalls(event, enabled, { skipGa4Purchase }).forEach(run);
}

/**
 * Called once by `<Tracking>` with the brand's IDs (each already re-checked
 * in `lib/seo.ts`). `skipGa4Purchase`: the server sends this brand's GA4
 * purchase (ADR-151 decision 9), so the browser sends Meta/TikTok only.
 */
export function configureTracking(ids: TrackingIds, opts: { skipGa4Purchase?: boolean; region?: string } = {}): void {
  if (configured) return;
  configured = true;
  skipGa4Purchase = opts.skipGa4Purchase ?? false;
  if (ids.ga4) {
    loadGa4(ids.ga4, opts.region);
    enabled.add("ga4");
  }
  if (ids.meta) {
    loadMeta(ids.meta);
    enabled.add("meta");
  }
  if (ids.tiktok) {
    loadTikTok(ids.tiktok);
    enabled.add("tiktok");
  }
  if (ids.clarity) {
    loadClarity(ids.clarity);
    enabled.add("clarity");
  }
  queue.splice(0).forEach(dispatch);
}

export function track(event: TrackEvent): void {
  if (typeof window === "undefined") return;
  if (!configured) {
    if (queue.length < QUEUE_CAP) queue.push(event);
    return;
  }
  dispatch(event);
}

/**
 * Before a full-page redirect (Confirm Pay → CHIP): gtag sends by beacon,
 * which survives the navigation; Meta and TikTok send by image/XHR, which
 * the navigation can cut off (ADR-151 decision 5).
 */
export function beforeLeaving(): Promise<void> {
  // ponytail: a fixed 300 ms wait, not per-vendor callbacks; the server
  // copy of `purchase` covers owned brands if a funnel step is ever lost.
  if (!enabled.has("meta") && !enabled.has("tiktok")) return Promise.resolve();
  return new Promise((resolve) => setTimeout(resolve, 300));
}

function localStore(): Storage | null {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

/** "Confirm Pay" succeeded: this browser may send the order's `purchase` (decision 7). */
export function markCheckoutHere(ref: string, kind: OrderKind, coupon: string | null, detail?: CheckoutMarker["detail"]): void {
  const store = localStore();
  if (store) markCheckout(store, ref, kind, coupon, Date.now(), detail);
}

/** The marker to send `purchase` with, or null when this browser didn't check out the order (or already sent it). */
export function claimPurchaseHere(ref: string): CheckoutMarker | null {
  const store = localStore();
  return store ? claimPurchase(store, ref) : null;
}


const TTCLID_KEY = "pg_ttclid";

/**
 * TikTok's click ID arrives on the landing URL and is gone by checkout, so
 * `<Tracking>` keeps it (ADR-151 decision 12). Seven days, like the
 * purchase markers.
 */
export function rememberClickIds(): void {
  try {
    const ttclid = new URLSearchParams(window.location.search).get("ttclid");
    if (ttclid) window.localStorage.setItem(TTCLID_KEY, JSON.stringify({ v: ttclid, at: Date.now() }));
  } catch {
    // Storage blocked: no click ID, nothing breaks.
  }
}

function storedTtclid(): string | null {
  try {
    const raw = window.localStorage.getItem(TTCLID_KEY);
    if (!raw) return null;
    const { v, at } = JSON.parse(raw) as { v: string; at: number };
    return Date.now() - at < 7 * 24 * 60 * 60 * 1000 ? v : null;
  } catch {
    return null;
  }
}

/** The `tracking` body field for Confirm Pay and the membership subscribe request. */
export function trackingContext(): TrackingContextBody | undefined {
  if (typeof window === "undefined") return undefined;
  const body = buildTrackingContext(document.cookie, window.location.pathname, storedTtclid());
  return Object.keys(body).length ? body : undefined;
}

/** ADR-140 2026-12-17 addendum (2), decision 9: a client navigation into another region's pages. */
export function setTrackingRegion(region: string): void {
  if (enabled.has("ga4")) window.gtag?.("set", { region });
}
