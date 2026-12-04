/**
 * ADR-148 G8: where sign-in returns to. Only a signed-in clipper path on this host is accepted,
 * never another host or an arbitrary path (no open redirect); anything else goes to the dashboard.
 */
const SIGNED_IN = ["/dashboard", "/campaigns", "/clips", "/earnings", "/accounts", "/profile"];

export function safeNext(value: string | null | undefined): string {
  if (typeof value !== "string") return "/dashboard";
  return SIGNED_IN.includes(value) || /^\/campaigns\/\d+$/.test(value) ? value : "/dashboard";
}
