import { Button } from "@/components/ui/button";
import type { OrderDetail } from "@/lib/orders";

/**
 * ADR-102 2026-11-15 addendum: a supplier result that arrived after this
 * order (or one of its combo legs) was final. Shown above the actions so the
 * admin checks the supplier before settling, resending or refunding.
 */
export default function LateSupplierResultBanner({
  order,
  canReopen = false,
  onReopen,
}: {
  order: OrderDetail;
  /** ADR-102 2026-12-01 addendum: a super admin, on an order the server says can be reopened. */
  canReopen?: boolean;
  /** No leg: the whole (single) order; a leg id: that combo leg. */
  onReopen?: (legId?: number) => void;
}) {
  const results = order.late_supplier_results ?? [];
  if (results.length === 0) return null;

  const supplierName = order.supplier?.name ?? "the supplier";
  const reopenableLegs = order.reopenable_leg_ids ?? [];

  return (
    <div className="mt-3 rounded-lg bg-danger-surface p-4 text-sm">
      <p className="font-medium text-danger-ink">The supplier reported a different result after this order was final.</p>
      <ul className="mt-2 space-y-1 text-ink-muted">
        {results.map((r) => (
          <li key={`${r.supplier_reference}-${r.outcome}`}>
            {r.leg_number !== null && <span className="font-medium text-ink">Leg {r.leg_number}: </span>}
            {r.outcome === "success"
              ? "reported success after it failed: the credit may already be with the player."
              : "reported failure after it was delivered: the player may not have the credit."}{" "}
            <span className="text-ink-subtle">
              ({r.supplier_reference}
              {r.created_at && `, ${new Date(r.created_at).toLocaleString()}`})
            </span>
            {canReopen && onReopen && r.leg_id !== null && reopenableLegs.includes(r.leg_id) && (
              <Button size="small" severity="danger" variant="outlined" className="ml-2" onClick={() => onReopen(r.leg_id ?? undefined)}>
                Reopen Leg {r.leg_number}
              </Button>
            )}
          </li>
        ))}
      </ul>
      <p className="mt-2 text-ink-muted">
        Check {supplierName}&apos;s transaction history and the customer before any refund, resend or settlement.
        {order.reopenable_after_late_failure || reopenableLegs.length > 0
          ? " If the credit never arrived, a super admin reopens the order: that records the supplier's refund and reverses the profit, so add no manual adjustment."
          : " Then record the matching manual adjustment in the supplier ledger."}
      </p>
      {canReopen && order.reopenable_after_late_failure && onReopen && (
        <div className="mt-3">
          <Button size="small" severity="danger" onClick={() => onReopen()}>
            Reopen Order
          </Button>
        </div>
      )}
    </div>
  );
}
