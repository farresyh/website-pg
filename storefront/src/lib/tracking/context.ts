/**
 * ADR-151 decision 12 (S4): the attribution context sent with Confirm Pay.
 * Checkout is a cross-site call to the API, so the vendors' first-party
 * cookies never reach it as cookies; the browser reads them here and sends
 * them as body fields. Every value is checked against the backend's rules
 * (`TrackingContextRules`) and dropped if it doesn't match, so a strange
 * cookie can never fail a checkout.
 *
 * Pure (cookie string, path, stored ttclid in; object out) for testing.
 */

type ContextKey = "ga_client_id" | "ga_session_id" | "fbp" | "fbc" | "ttp" | "ttclid" | "page_path";

/** Only the keys that had a valid value; the checkout payload takes it as a string record. */
export type TrackingContextBody = Record<string, string>;

const TOKEN = /^[A-Za-z0-9._-]{1,255}$/;

function cookies(cookieString: string): Map<string, string> {
  const map = new Map<string, string>();
  for (const part of cookieString.split(";")) {
    const eq = part.indexOf("=");
    if (eq < 0) continue;
    const name = part.slice(0, eq).trim();
    try {
      map.set(name, decodeURIComponent(part.slice(eq + 1).trim()));
    } catch {
      // A malformed cookie value is skipped, never thrown.
    }
  }
  return map;
}

/** `_ga` = `GA1.1.<random>.<timestamp>`; GA4's client_id is the last two parts. */
function gaClientId(value: string | undefined): string | undefined {
  const parts = value?.split(".") ?? [];
  if (parts.length < 4) return undefined;
  const id = `${parts[parts.length - 2]}.${parts[parts.length - 1]}`;
  return /^[0-9]+\.[0-9]+$/.test(id) ? id : undefined;
}

/**
 * `_ga_<stream>` holds the session: `GS1.1.<session>.<n>…` (older) or
 * `GS2.1.s<session>$o<n>$…` (newer).
 */
function gaSessionId(all: Map<string, string>): string | undefined {
  for (const [name, value] of all) {
    if (!name.startsWith("_ga_")) continue;
    const third = value.split(".")[2];
    const id = third?.startsWith("s") ? third.slice(1).split("$")[0] : third;
    if (id && /^[0-9]{1,32}$/.test(id)) return id;
  }
  return undefined;
}

function token(value: string | undefined | null): string | undefined {
  return value && TOKEN.test(value) ? value : undefined;
}

export function buildTrackingContext(cookieString: string, pathname: string, storedTtclid: string | null): TrackingContextBody {
  const all = cookies(cookieString);
  const body: Record<ContextKey, string | undefined> = {
    ga_client_id: gaClientId(all.get("_ga")),
    ga_session_id: gaSessionId(all),
    fbp: token(all.get("_fbp")),
    fbc: token(all.get("_fbc")),
    ttp: token(all.get("_ttp")),
    ttclid: token(storedTtclid),
    page_path: /^\/[^\s?#]{0,511}$/.test(pathname) ? pathname : undefined,
  };
  return Object.fromEntries(Object.entries(body).filter((entry): entry is [string, string] => entry[1] !== undefined));
}
