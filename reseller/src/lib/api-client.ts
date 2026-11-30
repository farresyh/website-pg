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
 * A 401 here means Sanctum rejected the bearer token outright (expired or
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
  ) {
    super(message);
    this.name = "ApiError";
  }
}

interface RequestOptions extends Omit<RequestInit, "body"> {
  body?: unknown;
  token?: string;
}

export async function apiFetch<T>(
  path: string,
  { body, token, headers, ...init }: RequestOptions = {},
): Promise<T> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    ...init,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...headers,
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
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

/** A binary GET (a PDF or CSV) with the bearer token; errors surface as `ApiError` like `apiFetch`. */
export async function apiBlob(path: string, { token }: { token?: string } = {}): Promise<Blob> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    headers: { Accept: "application/pdf, text/csv, application/json", ...(token ? { Authorization: `Bearer ${token}` } : {}) },
  });
  if (!response.ok) {
    handleUnauthenticated(response.status);
    const payload = await response.json().catch(() => null);
    throw new ApiError(response.status, payload?.code, payload?.message ?? `Request to ${path} failed (${response.status})`, payload?.errors);
  }
  return response.blob();
}

/**
 * The one portal download (receipts, statements): the routes are bearer-gated,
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
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: "POST",
    headers: {
      Accept: "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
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
