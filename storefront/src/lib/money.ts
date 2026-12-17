/**
 * ADR-154 decision 25: the storefront's one money formatter. Every amount a
 * customer sees goes through `formatMoney()`; a lint rule blocks new "RM"
 * literals (eslint.config.mjs). Amounts are in minor units (sen), as the API
 * will return them (`{minor, currency, display}`, ADR-154).
 */
import { z } from "zod";

/** Every currency a region sells in (ADR-154); the API's enums read this list. */
export const CURRENCIES = ["MYR", "SGD", "PHP"] as const;

export type Currency = (typeof CURRENCIES)[number];

/** The API's money object (`App\\Support\\Money::json()`): every wire schema reads this one. */
export const MoneyWireSchema = z.object({ minor: z.number(), currency: z.string(), display: z.string() });

/**
 * Each currency's symbol and decimals: the backend's `Region::symbol()` and
 * `Region::exponent()`, which write the API's `display`. Kept equal by hand
 * (money.test.ts checks this side against the display the backend writes).
 */
const CURRENCY: Record<Currency, { symbol: string; exponent: number }> = {
  // eslint-disable-next-line no-restricted-syntax -- the one place the symbol lives.
  MYR: { symbol: "RM", exponent: 2 },
  SGD: { symbol: "S$", exponent: 2 },
  PHP: { symbol: "₱", exponent: 2 },
};

/** The symbol alone, for an amount the customer types (an input's prefix). */
export function currencySymbol(currency: Currency): string {
  return CURRENCY[currency].symbol;
}

/**
 * `compact` drops ".00" from a whole amount ("RM100"), for round figures in
 * copy. Thousands are grouped ("RM1,234.50"), as the backend's
 * `App\Support\Money::format` writes the API's `display`.
 */
export function formatMoney(minor: number, currency: Currency, { compact = false } = {}): string {
  return format(minor, CURRENCY[currency].symbol, CURRENCY[currency].exponent, compact);
}

function format(minor: number, symbol: string, exponent: number, compact: boolean): string {
  const major = Math.abs(minor) / 10 ** exponent;
  const digits = major.toLocaleString("en-US", {
    minimumFractionDigits: compact && Number.isInteger(major) ? 0 : exponent,
    maximumFractionDigits: exponent,
  });
  // U+2212, as the backend's display writes a negative amount.
  return `${minor < 0 ? "−" : ""}${symbol}${digits}`;
}

/**
 * An amount as the API gives it (ADR-154 2026-12-14 4c addendum): `display`
 * is shown as is; `minor` is for sums and comparisons, in `currency`.
 */
export interface Money {
  minor: number;
  currency: string;
  display: string;
}

/**
 * ADR-154 2026-12-16 PR 7b addendum, point 12: a ringgit amount as a money
 * object, for the Malaysia-only screens whose API still speaks sen (Joki,
 * Night Market, the reseller price list). Every other amount comes from the API.
 */
export function myr(minor: number): Money {
  return { minor, currency: "MYR", display: formatMoney(minor, "MYR") };
}

/** An amount in major units (S$12.50 → 12.5), for tracking values and JSON-LD prices. */
export function toMajor(money: Pick<Money, "minor" | "currency">): number {
  return money.minor / 10 ** (money.currency in CURRENCY ? CURRENCY[money.currency as Currency].exponent : 2);
}

/** A sum or difference of amounts in one currency, written the same way; a currency we do not sell in shows its code, as the backend does. */
export function formatIn(currency: string, minor: number, { compact = false }: { compact?: boolean } = {}): string {
  return currency in CURRENCY ? formatMoney(minor, currency as Currency, { compact }) : format(minor, `${currency} `, 2, compact);
}

/**
 * A decimal ringgit amount in sen, for the Malaysia-only surfaces whose API
 * still speaks ringgit (membership, joki, the reseller price list). Every
 * amount a customer abroad can see comes as a `Money` from the API instead
 * (ADR-154 2026-12-14 4c addendum); membership abroad is PR 5.
 */
export function toMinor(major: number): number {
  return Math.round(Math.round(major * 1000) / 10);
}
