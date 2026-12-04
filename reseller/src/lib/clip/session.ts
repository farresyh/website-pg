/**
 * ADR-148 (PekanClip): the clipper session, separate from the portal's (`lib/session.ts`). The
 * bearer token lives in `sessionStorage` (ADR-009), and the presence-only httpOnly cookie
 * `pekanclip_session` lets `proxy.ts` send signed-out visitors to the sign-in page. Both are bound
 * to the clippers host, so a portal session never meets a clipper one.
 */

export const CLIP_SESSION_COOKIE = "pekanclip_session";
const STORAGE_KEY = "pekanclip_session";
export const CLIP_SESSION_EVENT = "pekanclip-session-change";

export interface ClipperProfile {
  id: number;
  display_name: string;
  email: string;
  country: string;
  language: string;
  status: string;
  phone?: string;
  date_of_birth?: string | null;
  joined_at?: string | null;
  sign_in_method?: "password" | "google";
}

export interface ClipSession {
  token: string;
  clipper: ClipperProfile;
}

export function getClipSession(): ClipSession | null {
  if (typeof window === "undefined") return null;
  const raw = window.sessionStorage.getItem(STORAGE_KEY);
  if (!raw) return null;
  try {
    return JSON.parse(raw) as ClipSession;
  } catch {
    return null;
  }
}

export function setClipSession(session: ClipSession): void {
  window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(session));
  window.dispatchEvent(new Event(CLIP_SESSION_EVENT));
}

export function clearClipSession(): void {
  window.sessionStorage.removeItem(STORAGE_KEY);
  window.dispatchEvent(new Event(CLIP_SESSION_EVENT));
}
