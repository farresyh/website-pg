import { clearClipSession, type ClipperProfile, type ClipSession } from "@/lib/clip/session";

/**
 * ADR-148 (PekanClip): calls to the backend's `/api/clipper/*` endpoints. Its own small fetch
 * rather than `lib/api-client.ts`, whose 401 handling belongs to the portal session.
 */
const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

export class ClipApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public reason?: string,
    public errors?: Record<string, string[]>,
  ) {
    super(message);
    this.name = "ClipApiError";
  }
}

async function request<T>(path: string, init: { method?: string; body?: unknown; token?: string } = {}): Promise<T> {
  const response = await fetch(`${API_BASE_URL}/api/clipper${path}`, {
    method: init.method ?? "GET",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...(init.token ? { Authorization: `Bearer ${init.token}` } : {}),
    },
    body: init.body === undefined ? undefined : JSON.stringify(init.body),
  });
  const payload = await response.json().catch(() => null);

  if (!response.ok) {
    if (response.status === 401 && typeof window !== "undefined") {
      await signOutLocally();
      window.location.href = "/login";
    }
    throw new ClipApiError(response.status, payload?.message ?? `Request failed (${response.status})`, payload?.reason, payload?.errors);
  }

  return payload as T;
}

export interface SignUpAnswers {
  display_name: string;
  email?: string;
  /** ADR-148 PR 7 (M7): a Google sign-up sends its ticket and nonce instead of the email. */
  google_ticket?: string;
  nonce?: string;
  phone: string;
  country: string;
  language: string;
  date_of_birth: string;
  accept_terms: boolean;
  consent_cross_border: boolean;
  turnstile_token: string;
}

export const getSignupStatus = () => request<{ open: boolean; terms_version: number }>("/status");
export const register = (answers: SignUpAnswers) => request<{ message: string }>("/register", { method: "POST", body: answers });
export const setPassword = (body: { token: string; email: string; password: string; password_confirmation: string }) =>
  request<{ message: string }>("/set-password", { method: "POST", body });
export const forgotPassword = (email: string) => request<{ message: string }>("/forgot-password", { method: "POST", body: { email } });
export const getMe = (token: string) => request<{ clipper: ClipperProfile }>("/me", { token });

/** Sign-in goes through the app's own route handler, which also sets the presence cookie. */
export async function login(email: string, password: string): Promise<ClipSession> {
  const response = await fetch("/api/clip-login", {
    method: "POST",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify({ email, password }),
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ClipApiError(response.status, payload?.errors?.email?.[0] ?? payload?.message ?? "Sign-in failed.", undefined, payload?.errors);
  }
  return { token: payload.token, clipper: payload.clipper };
}

/**
 * ADR-148 PR 7 (M5): the browser nonce that ties a Google sign-in to this tab. Only its hash
 * reaches the server at the start; the one-time code is exchanged with the nonce itself.
 */
const GOOGLE_NONCE_KEY = "pekanclip_google_nonce";
const GOOGLE_SIGNUP_KEY = "pekanclip_google_signup";

export interface GoogleSignup {
  ticket: string;
  email: string;
  display_name: string | null;
}

export async function startGoogleSignIn(): Promise<void> {
  const bytes = crypto.getRandomValues(new Uint8Array(32));
  const nonce = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
  window.sessionStorage.setItem(GOOGLE_NONCE_KEY, nonce);
  const { url } = await request<{ url: string }>("/oauth/google/start", { method: "POST", body: { nonce } });
  window.location.assign(url);
}

export const googleNonce = () => window.sessionStorage.getItem(GOOGLE_NONCE_KEY);

export function pendingGoogleSignup(): GoogleSignup | null {
  try {
    return JSON.parse(window.sessionStorage.getItem(GOOGLE_SIGNUP_KEY) ?? "null") as GoogleSignup | null;
  } catch {
    return null;
  }
}

export function setPendingGoogleSignup(signup: GoogleSignup | null): void {
  if (signup) window.sessionStorage.setItem(GOOGLE_SIGNUP_KEY, JSON.stringify(signup));
  else window.sessionStorage.removeItem(GOOGLE_SIGNUP_KEY);
}

/**
 * Through the app's own route handler, which sets the presence cookie when a session comes back:
 * `exchange` trades the callback's code; `register` finishes a Google sign-up.
 */
export async function googleSession(
  body: { action: "exchange"; code: string; nonce: string } | ({ action: "register" } & SignUpAnswers),
): Promise<ClipSession | { signup: GoogleSignup }> {
  const response = await fetch("/api/clip-google", {
    method: "POST",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify(body),
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ClipApiError(response.status, payload?.message ?? "Sign-in failed.", payload?.reason, payload?.errors);
  }
  return payload?.signup ? { signup: payload.signup } : { token: payload.token, clipper: payload.clipper };
}

/** ADR-148 PR 7 (F11): connected platform accounts. */
export interface ConnectedAccount {
  id: number;
  platform: "tiktok" | "youtube";
  display_name: string | null;
  avatar_url: string | null;
  connected_at: string | null;
  needs_reconnect: boolean;
}

export const getAccounts = (token: string) => request<{ accounts: ConnectedAccount[]; max_per_platform: number }>("/accounts", { token });
export const connectTikTok = (token: string) => request<{ url: string }>("/accounts/tiktok/connect", { method: "POST", token });
export const disconnectAccount = (token: string, id: number) => request<{ message: string }>(`/accounts/${id}`, { method: "DELETE", token });

async function signOutLocally(token?: string): Promise<void> {
  clearClipSession();
  await fetch("/api/clip-logout", { method: "POST", headers: token ? { Authorization: `Bearer ${token}` } : {} }).catch(() => null);
}

export const logout = (token: string) => signOutLocally(token);
