/** Sen as "RM 1,234.50", the admin's one look for ringgit; "—" when there is no figure. Accounting brackets negatives: `rmAccounting`. */
export function formatRm(sen: number | null | undefined): string {
  if (sen === null || sen === undefined) return "—";

  return `RM ${(sen / 100).toLocaleString("en-MY", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

/** What a customer was charged, stored in minor units (336 = "SGD 3.36"); ringgit as `formatRm` writes it. */
export function formatCharge(minor: number, currency: string): string {
  return currency === "MYR" ? formatRm(minor) : `${currency} ${(minor / 100).toFixed(2)}`;
}

/** A supplier's amount, stored in whole units, never sen (3700000 = "3,700,000" IDR). IDR has no decimals. */
export function formatSupplierNumber(amount: number | string, currency: string): string {
  const decimals = currency === "IDR" ? 0 : 2;

  return Number(amount).toLocaleString("en-MY", { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

/** `formatSupplierNumber` with its currency: "IDR 3,700,000". */
export function formatSupplierAmount(amount: number | string, currency: string): string {
  return `${currency} ${formatSupplierNumber(amount, currency)}`;
}
