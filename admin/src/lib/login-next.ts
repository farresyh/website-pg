/**
 * ADR-155 decision 2 (S10): after sign-in, the login page goes back to an
 * agent's OAuth authorize page on the API, and nowhere else (no open
 * redirect). Anything else lands on the dashboard.
 */
export function safeLoginNext(next: string | null, apiBaseUrl: string): string | null {
  if (!next) return null;
  try {
    const target = new URL(next);
    const api = new URL(apiBaseUrl);
    return target.origin === api.origin && target.pathname === "/oauth/authorize" && !target.username && !target.password ? target.href : null;
  } catch {
    return null;
  }
}
