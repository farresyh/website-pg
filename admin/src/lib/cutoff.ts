/** ADR-147: a supplier cutoff as "23:00–00:30 WIB", or null when the product has none. */
export function formatCutoff(product: { cutoff_start_min?: number | null; cutoff_end_min?: number | null }): string | null {
  const { cutoff_start_min: start, cutoff_end_min: end } = product;
  if (start == null || end == null) return null;
  const hhmm = (min: number) => `${String(Math.floor(min / 60)).padStart(2, "0")}:${String(min % 60).padStart(2, "0")}`;
  return `${hhmm(start)}–${hhmm(end)} WIB`;
}
