/**
 * What the browser remembers about the signed-in account.
 *
 * ADR-159 decision 2: a reseller's token is in a cookie no script can read, so
 * its record holds no token (`token: ""`) and sits in `localStorage`, shared by
 * every tab. An affiliate, and an admin impersonating one, still carry a bearer
 * token, which stays in this tab's `sessionStorage` (ADR-009). This tab's own
 * record wins over the shared one.
 */

import type { AffiliateSessionPayload } from "@/lib/auth";

// ADR-072 PR-A: storage key intentionally left unrenamed — see the note on
// SESSION_COOKIE_NAME in lib/auth.ts. Both this key and that cookie name
// still read "reseller" on purpose.
const STORAGE_KEY = "kerox_reseller_session";

// Fired on same-tab writes so useClientSession() picks up a login/logout
// immediately — the native "storage" event only fires in *other* tabs.
export const SESSION_CHANGE_EVENT = "kerox-reseller-session-change";

function read(storage: Storage): AffiliateSessionPayload | null {
  const raw = storage.getItem(STORAGE_KEY);
  if (!raw) return null;

  try {
    return JSON.parse(raw) as AffiliateSessionPayload;
  } catch {
    return null;
  }
}

export function getClientSession(): AffiliateSessionPayload | null {
  if (typeof window === "undefined") return null;
  return read(window.sessionStorage) ?? read(window.localStorage);
}

export function setClientSession(session: AffiliateSessionPayload): void {
  if (session.token === "") {
    window.sessionStorage.removeItem(STORAGE_KEY);
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(session));
  } else {
    window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(session));
  }
  window.dispatchEvent(new Event(SESSION_CHANGE_EVENT));
}

export function clearClientSession(): void {
  window.sessionStorage.removeItem(STORAGE_KEY);
  window.localStorage.removeItem(STORAGE_KEY);
  window.dispatchEvent(new Event(SESSION_CHANGE_EVENT));
}
