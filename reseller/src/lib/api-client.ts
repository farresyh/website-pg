/**
 * Thin fetch wrapper around the Laravel backend API.
 *
 * All money/pricing/auth logic lives in Laravel, per foundation-security.md.
 * This client never computes or trusts a price/fee/profit value itself — it
 * only forwards requests and surfaces whatever the backend returns.
 */

import { clearClientSession } from "@/lib/session";

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

/**
 * A 401 here means Sanctum rejected the sign-in outright (expired or
 * revoked) — distinct from a 403 (authenticated but wrong role), which
 * callers still handle themselves. Sanctum tokens gained a real expiration
 * 2026-08-14 (previously `null` forever, foundation-security.md gap); this
 * is the one central place to react to that instead of every page growing
 * its own expired-session redirect.
 */
function handleUnauthenticated(status: number): void {
  if (status !== 401 || typeof window === "undefined") return;
  clearClientSession();
  if (window.location.pathname !== "/login") {
    window.location.href = "/login";
  }
}

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string | undefined,
    message: string,
    // Laravel's field-level validation bag (422 responses). Most callers
    // only need `message`; the set-password page needs to tell an
    // `errors.email` (bad/expired token) response apart from an
    // `errors.password` (weak/mismatched) one — ADR-058 set-password
    // addendum decision 1.
    public errors?: Record<string, string[]>,
    /** What a refusal carries besides its words (ADR-159: the new price, the earlier order). */
    public details?: Record<string, unknown>,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

/**
 * How a call proves who is asking. A token: an impersonating admin's bearer. An
 * empty token: a normal sign-in, whose cookie the browser adds; the header is what
 * the API asks for with it (ADR-159 decision 2). None: a public call, sent without
 * cookies because the sign-up pages' own host may not send them.
 */
function auth(token: string | undefined): { headers: Record<string, string>; credentials?: RequestCredentials } {
  if (token === undefined) return { headers: {} };
  return token === "" ? { headers: { "X-Portal": "1" }, credentials: "include" } : { headers: { Authorization: `Bearer ${token}` } };
}

/**
 * ADR-159: a change that needs an emailed code is refused with
 * `email_code_required`. The dialog in the portal shell registers itself here;
 * it answers true once a code was accepted, and the call is sent again.
 */
let askForEmailCode: (() => Promise<boolean>) | null = null;

export function onEmailCodeRequired(handler: (() => Promise<boolean>) | null): void {
  askForEmailCode = handler;
}

interface RequestOptions extends Omit<RequestInit, "body"> {
  body?: unknown;
  token?: string;
}

export async function apiFetch<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const { body, token, headers, ...init } = options;
  const proof = auth(token);
  const response = await fetch(`${API_BASE_URL}${path}`, {
    ...init,
    credentials: proof.credentials,
    headers: { Accept: "application/json", "Content-Type": "application/json", ...proof.headers, ...headers },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  const payload = await response.json().catch(() => null);

  if (!response.ok) {
    if (payload?.code === "email_code_required" && askForEmailCode !== null && (await askForEmailCode())) {
      return apiFetch<T>(path, options);
    }
    handleUnauthenticated(response.status);
    throw new ApiError(
      response.status,
      payload?.code,
      payload?.message ?? `Request to ${path} failed (${response.status})`,
      payload?.errors,
      payload?.details,
    );
  }

  return payload as T;
}

/** A binary GET (a PDF or CSV) as the signed-in account; errors surface as `ApiError` like `apiFetch`. */
export async function apiBlob(path: string, { token }: { token?: string } = {}): Promise<Blob> {
  const proof = auth(token);
  const response = await fetch(`${API_BASE_URL}${path}`, {
    credentials: proof.credentials,
    headers: { Accept: "application/pdf, text/csv, application/json", ...proof.headers },
  });
  if (!response.ok) {
    handleUnauthenticated(response.status);
    const payload = await response.json().catch(() => null);
    throw new ApiError(response.status, payload?.code, payload?.message ?? `Request to ${path} failed (${response.status})`, payload?.errors);
  }
  return response.blob();
}

/**
 * The one portal download (receipts, statements): the routes need the sign-in,
 * so the file is fetched as a Blob and handed to the browser (ADR-152 decision 9).
 */
export async function downloadFile(path: string, filename: string, token: string): Promise<void> {
  const url = URL.createObjectURL(await apiBlob(path, { token }));
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  // Revoking at once can cancel the download in Safari.
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * Multipart upload variant of apiFetch — a `FormData` body must never
 * be JSON.stringify'd or sent with an explicit `Content-Type` (the
 * browser sets the multipart boundary itself); everything else
 * (base URL, auth header, error handling) matches apiFetch exactly.
 */
export async function apiUpload<T>(
  path: string,
  formData: FormData,
  { token }: { token?: string } = {},
): Promise<T> {
  const proof = auth(token);
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: "POST",
    credentials: proof.credentials,
    headers: { Accept: "application/json", ...proof.headers },
    body: formData,
  });

  const payload = await response.json().catch(() => null);

  if (!response.ok) {
    handleUnauthenticated(response.status);
    throw new ApiError(
      response.status,
      payload?.code,
      payload?.message ?? `Request to ${path} failed (${response.status})`,
      payload?.errors,
    );
  }

  return payload as T;
}
