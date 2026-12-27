import { apiFetch } from "@/lib/api-client";
import { clearClientSession, getClientSession } from "@/lib/session";

/**
 * Ends the sign-in on the API, then here. The browser calls the API itself:
 * only it holds a reseller's cookie (ADR-159). Best effort on the API side, so
 * a dead connection still signs this browser out.
 * @returns false when the gate cookie could not be cleared, which would send the next visit back in
 */
export async function signOut(): Promise<boolean> {
  const session = getClientSession();
  if (session) {
    await apiFetch("/api/affiliate/logout", { method: "POST", token: session.token }).catch(() => null);
  }
  const cleared = await fetch("/api/logout", { method: "POST" }).then((r) => r.ok, () => false);
  clearClientSession();
  return cleared;
}
