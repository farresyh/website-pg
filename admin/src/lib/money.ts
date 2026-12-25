/** Sen as "RM 1234.50". */
export function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

/** Sen as "RM 1,234.50". */
export function formatRmGrouped(sen: number): string {
  return `RM ${(sen / 100).toLocaleString("en-MY", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}
