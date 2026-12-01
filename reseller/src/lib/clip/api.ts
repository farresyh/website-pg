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
  email: string;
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

async function signOutLocally(token?: string): Promise<void> {
  clearClipSession();
  await fetch("/api/clip-logout", { method: "POST", headers: token ? { Authorization: `Bearer ${token}` } : {} }).catch(() => null);
}

export const logout = (token: string) => signOutLocally(token);
