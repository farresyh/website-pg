/**
 * ADR-154 decision 25: the storefront's one money formatter. Every amount a
 * customer sees goes through `formatMoney()`; a lint rule blocks new "RM"
 * literals (eslint.config.mjs). Amounts are in minor units (sen), as the API
 * will return them (`{minor, currency, display}`, ADR-154).
 */
export type Currency = "MYR";

// eslint-disable-next-line no-restricted-syntax -- the one place the symbol lives.
const SYMBOL: Record<Currency, string> = { MYR: "RM" };

/** The symbol alone, for an amount the customer types (an input's prefix). */
export function currencySymbol(currency: Currency = "MYR"): string {
  return SYMBOL[currency];
}

/** `compact` drops ".00" from a whole amount ("RM100"), for round figures in copy. */
export function formatMoney(minor: number, currency: Currency = "MYR", { compact = false } = {}): string {
  const major = Math.abs(minor) / 100;
  const digits = compact && Number.isInteger(major) ? String(major) : major.toFixed(2);
  return `${minor < 0 ? "-" : ""}${SYMBOL[currency]}${digits}`;
}

/**
 * A decimal ringgit amount in sen. Each caller still holds money as a
 * decimal; ADR-154's money core moves them to minor units from the API.
 */
export function toMinor(major: number): number {
  return Math.round(Math.round(major * 1000) / 10);
}
