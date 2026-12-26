import Button from "@/components/ui/Button";

interface MobileCheckoutBarProps {
  /** Already formatted, in the currency being charged. */
  total: string;
  /** Every step is done. */
  ready: boolean;
  /** ADR-131 decision 20: false on a branded domain not yet approved for payments. */
  paymentsEnabled: boolean;
  onReview: () => void;
}

/**
 * Sticky mobile summary bar: always in reach, no scrolling to the bottom of
 * the package list to find the total or the CTA (ADR-071 PR3). Replaces the
 * bottom nav on the order pages; desktop has OrderSummarySidebar instead.
 */
export default function MobileCheckoutBar({ total, ready, paymentsEnabled, onReview }: MobileCheckoutBarProps) {
  return (
    <div className="fixed inset-x-0 bottom-0 z-50 border-t-2 border-ink bg-surface-container-lowest px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] neo-lg lg:hidden">
      <div className="mx-auto flex max-w-[560px] items-center gap-3">
        <div className="min-w-0 flex-1">
          <p className="font-display text-[10px] font-bold uppercase tracking-wide text-on-surface-variant">Total</p>
          <p className="font-mono text-lg font-bold text-primary-on-surface">{total}</p>
        </div>
        <Button onClick={onReview} disabled={!(ready && paymentsEnabled)} size="sm" className="shrink-0">
          {!paymentsEnabled ? "Unavailable" : ready ? "Review & Pay" : "Complete steps"}
        </Button>
      </div>
    </div>
  );
}
