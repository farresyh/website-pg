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
  /** ADR-116 2026-12-13 addendum: the country the phone is read in. */
  phone_country: string;
  country: string;
  language: string;
  date_of_birth: string;
  accept_terms: boolean;
  consent_cross_border: boolean;
  turnstile_token: string;
}

/** ADR-148 F8, G3: every rule the site shows. Never type these numbers into a page. */
export interface ClipRules {
  rate_min_sen: number;
  rate_max_sen: number;
  /** A new campaign's usual terms (2026-12-24 addendum M5); each campaign shows its own. */
  default_rate_sen: number;
  default_min_views: number;
  default_max_per_clip_sen: number;
  tracking_days: number;
  payout_first_day: number;
  payout_last_day: number;
  payout_min_my_sen: number;
  payout_min_foreign_sen: number;
  tt_fee_sen: number;
  first_clips_reviewed: number;
  platform_fee: boolean;
  support_email: string;
}

/** `launched`: PekanClip's first opening of sign-ups, never cleared (SEO/GEO addendum G3). */
export interface ClipSiteStatus {
  open: boolean;
  launched: boolean;
  terms_version: number;
  rules: ClipRules;
}

export const getSignupStatus = () => request<ClipSiteStatus>("/status");
export const register = (answers: SignUpAnswers) => request<{ message: string }>("/register", { method: "POST", body: answers });
export const setPassword = (body: { token: string; email: string; password: string; password_confirmation: string }) =>
  request<{ message: string }>("/set-password", { method: "POST", body });
export const forgotPassword = (email: string) => request<{ message: string }>("/forgot-password", { method: "POST", body: { email } });
export const getMe = (token: string) => request<{ clipper: ClipperProfile }>("/me", { token });

/**
 * Security review 2026-12-06: the browser signs in against Laravel directly, so its rate limits,
 * Turnstile and the terms-acceptance record see the clipper's own IP (Laravel trusts Cloudflare's
 * forwarded IP, never Vercel's). Then the app's route sets the presence-only cookie, as the
 * admin's does (ADR-121). The cookie is a redirect gate, not a security boundary.
 */
async function markSignedIn(): Promise<void> {
  await fetch("/api/clip-login", { method: "POST" });
}

export async function login(email: string, password: string): Promise<ClipSession> {
  const session = await request<ClipSession>("/login", { method: "POST", body: { email, password } }).catch((error: unknown) => {
    if (error instanceof ClipApiError && error.errors?.email?.[0]) error.message = error.errors.email[0];
    throw error;
  });
  await markSignedIn();
  return { token: session.token, clipper: session.clipper };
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

/** G8: where to land after a Google round trip; read back through `safeNext`. */
export const NEXT_KEY = "pekanclip_next";

export async function startGoogleSignIn(next?: string | null): Promise<void> {
  if (next) window.sessionStorage.setItem(NEXT_KEY, next);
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
 * Straight to Laravel (see `login`): `exchange` trades the callback's code; `register` finishes a
 * Google sign-up. The presence cookie is set when a session comes back.
 */
export async function googleSession(
  body: { action: "exchange"; code: string; nonce: string } | ({ action: "register" } & SignUpAnswers),
): Promise<ClipSession | { signup: GoogleSignup }> {
  const { action, ...rest } = body;
  const payload = await request<{ token?: string; clipper?: ClipperProfile; signup?: GoogleSignup }>(
    action === "exchange" ? "/oauth/google/exchange" : "/register",
    { method: "POST", body: rest },
  );
  if (payload.signup) return { signup: payload.signup };
  if (typeof payload.token !== "string" || !payload.clipper) throw new ClipApiError(500, "Sign-in failed.");
  await markSignedIn();
  return { token: payload.token, clipper: payload.clipper };
}

/** ADR-148 PR 7 (F11): connected platform accounts. */
export type ClipPlatform = "tiktok" | "youtube";

export interface ConnectedAccount {
  id: number;
  platform: ClipPlatform;
  display_name: string | null;
  avatar_url: string | null;
  connected_at: string | null;
  needs_reconnect: boolean;
}

/** `platforms`: what this clipper may connect now (Y10: YouTube only for test clippers until it opens). */
export const getAccounts = (token: string) => request<{ accounts: ConnectedAccount[]; platforms: ClipPlatform[]; max_per_platform: number }>("/accounts", { token });
/**
 * Security review 2026-12-06 (connect CSRF): like Google sign-in, a platform connect is tied to this
 * tab's nonce. The platform's callback hands back a one-time code, and only this tab, signed in as the
 * same clipper, can finish it.
 */
const nonceKey = (platform: ClipPlatform) => `pekanclip_${platform}_nonce`;

export async function connectPlatform(token: string, platform: ClipPlatform): Promise<{ url: string }> {
  const bytes = crypto.getRandomValues(new Uint8Array(32));
  const nonce = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
  window.sessionStorage.setItem(nonceKey(platform), nonce);
  return request<{ url: string }>(`/accounts/${platform}/connect`, { method: "POST", token, body: { nonce } });
}

export async function finishConnect(token: string, platform: ClipPlatform, code: string): Promise<void> {
  const nonce = window.sessionStorage.getItem(nonceKey(platform)) ?? "";
  window.sessionStorage.removeItem(nonceKey(platform));
  await request<{ connected: string }>(`/accounts/${platform}/finish`, { method: "POST", token, body: { code, nonce } });
}
export const disconnectAccount = (token: string, id: number) => request<{ message: string }>(`/accounts/${id}`, { method: "DELETE", token });

/* ADR-148 PR 8 (G1, G2, G4, G6): the clipper site's reads and writes. */

export type CampaignStatus = "open" | "almost_full" | "budget_full" | "closed";
export type ClipStatus = "counting" | "in_review" | "held" | "final" | "rejected" | "unavailable";

export interface CampaignCard {
  id: number;
  title: string;
  kol_name: string;
  cover_image_url: string | null;
  hashtags: string[];
  platforms: string[];
  rate_per_1k_sen: number;
  /** 0 = no minimum, no cap. */
  min_views: number;
  max_per_clip_sen: number;
  budget_sen: number;
  budget_left_sen: number;
  budget_used_percent: number;
  status: CampaignStatus;
  your_clips?: number;
}

/** P2, P3: a campaign as its public page shows it: how many source links, never the links. */
export interface PublicCampaign extends CampaignCard {
  brief: string;
  must_include: string | null;
  source_count: number;
}

export interface CampaignDetail extends CampaignCard {
  brief: string;
  must_include: string | null;
  source_links: string[];
}

export interface ClipRowData {
  id: number;
  campaign: { id: number; title: string | null; cover_image_url: string | null };
  platform: string;
  account: string | null;
  video_url: string | null;
  submitted_at: string;
  tracking_ends_at: string;
  counted_views: number | null;
  /** The clip's own limits, frozen at submit; 0 = none. */
  min_views: number;
  max_per_clip_sen: number;
  earned_sen: number;
  status: ClipStatus;
  counting_day: number | null;
  status_reason: string | null;
  /** Y24: why it is in review, only when the clipper may know. */
  review_note: "disclosure" | "first_clips" | null;
  unavailable_day: number | null;
}

export interface Ladder {
  in_review_sen: number;
  ready_sen: number;
  still_counting_sen: number;
  in_payout_sen: number;
  paid_sen: number;
}

export interface NextPayout {
  period: string;
  amount_sen: number;
  min_sen: number;
  transfer_fee_sen: number;
  method: { bank_name: string; bank_account_no: string | null; bank_country: string | null } | null;
}

export interface Overview {
  metrics: { views_30d: number; earned_this_month_sen: number; ready_sen: number; clips_submitted: number };
  ladder: Ladder;
  next_payout: NextPayout;
  recent_clips: ClipRowData[];
  your_campaigns: CampaignCard[];
  has_connected_account: boolean;
}

export interface PayoutsPayload {
  balance_sen: number;
  held_for_review_sen: number;
  min: number;
  transfer_fee: number;
  bank: { legal_name: string | null; bank_name: string; bank_account_no: string | null; bank_account_holder: string; bank_country: string | null; swift_bic: string | null } | null;
  payouts: { id: number; payout_period: string; amount_sen: number; transfer_fee_sen: number; sent_sen: number; status: string; transferred_on: string | null; method: { bank_name: string; bank_account_no: string | null; bank_country: string | null } }[];
}

export interface BankForm {
  legal_name: string;
  bank_name: string;
  bank_account_no: string;
  bank_account_holder: string;
  bank_country: string;
  swift_bic: string | null;
}

export type ClipTab = "all" | "counting" | "in_review" | "final" | "unavailable";
export interface ClipFilters {
  tab?: ClipTab;
  platform?: string;
  q?: string;
  sort?: "newest" | "views" | "earned";
}

const query = (filters: ClipFilters) => {
  const params = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== undefined && v !== "" && v !== "all") as [string, string][]);
  return params.size ? `?${params}` : "";
};

export const getOpenCampaigns = () => request<{ campaigns: CampaignCard[] }>("/open-campaigns");
export const getOverview = (token: string) => request<Overview>("/overview", { token });
export const getCampaigns = (token: string) => request<{ campaigns: CampaignCard[] }>("/campaigns", { token });
export const getCampaign = (token: string, id: number) => request<{ campaign: CampaignDetail; your_clips: ClipRowData[] }>(`/campaigns/${id}`, { token });
export const getClips = (token: string, filters: ClipFilters) =>
  request<{ data: ClipRowData[]; counts: Record<ClipTab, number>; platforms: string[] }>(`/clips${query(filters)}`, { token });
export const submitClip = (token: string, campaignId: number, link: string) =>
  request<{ clip: ClipRowData }>("/clips", {
    method: "POST",
    token,
    body: { campaign_id: campaignId, link, declared_disclosure: true, declared_hashtag: true, declared_own_public: true },
  });
export const getPayouts = (token: string) => request<PayoutsPayload>("/payouts", { token });
export const updateBank = (token: string, body: BankForm) => request<PayoutsPayload>("/bank", { method: "PUT", token, body });
export const updateProfile = (token: string, body: { display_name: string; phone: string; phone_country: string; country: string; language: string }) =>
  request<{ clipper: ClipperProfile }>("/profile", { method: "PUT", token, body });

async function signOutLocally(token?: string): Promise<void> {
  clearClipSession();
  await fetch("/api/clip-logout", { method: "POST", headers: token ? { Authorization: `Bearer ${token}` } : {} }).catch(() => null);
}

export const logout = (token: string) => signOutLocally(token);
