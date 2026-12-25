import type { CostVsCheckoutFigure } from "@/lib/delivery-log-entries";
import { formatRm } from "@/lib/money";

/**
 * ADR-106 2026-11-02 addendum: a delivered unit's cost against its checkout
 * cost. Red when it cost more, green when less. "catalog" marks a figure
 * resting on the catalog cost, not the supplier's real charge.
 */
export default function CostVsCheckoutText({ figure }: { figure: CostVsCheckoutFigure | null }) {
  if (figure === null) return <span className="text-ink-subtle">—</span>;

  const tone =
    figure.sen > 0
      ? "font-medium text-danger-ink"
      : figure.sen < 0
        ? "font-medium text-success-ink"
        : "text-ink-muted";

  return (
    <span className={tone}>
      {figure.sen > 0 ? "+" : figure.sen < 0 ? "−" : ""}{formatRm(Math.abs(figure.sen))}
      {figure.basis !== "real" && <span className="ms-1 text-theme-xs font-normal text-ink-subtle">(catalog)</span>}
    </span>
  );
}
