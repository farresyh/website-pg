"use client";

import { useEffect, useState } from "react";
import { useConfirm } from "@/components/common/useConfirm";
import ComboLegBreakdown from "@/components/orders/ComboLegBreakdown";
import ConfirmFailedModal from "@/components/orders/ConfirmFailedModal";
import DeliveryLogsTable from "@/components/orders/DeliveryLogsTable";
import MarkDeliveredModal from "@/components/orders/MarkDeliveredModal";
import NeedsReviewBanner from "@/components/orders/NeedsReviewBanner";
import OrderDetailCards from "@/components/orders/OrderDetailCards";
import RefundInformationCards from "@/components/orders/RefundInformationCards";
import { StatusText, deliveryStatusSeverity } from "@/components/orders/StatusText";
import ReplaySandboxOrderModal from "@/components/sandbox/ReplaySandboxOrderModal";
import { Button } from "@/components/ui/button";
import { notify } from "@/components/ui/toast";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { formatRm } from "@/lib/money";
import {
  advanceSandboxOrder,
  deleteSandboxOrder,
  getSandboxOrder,
  refundSandboxOrder,
  scenarioLabel,
  type SandboxOrderDetail,
} from "@/lib/sandboxOrders";

const REFRESH_MS = 4_000;

/** What the person is looking at while the order is on its way; null when it has come to rest. */
function waitingText(order: SandboxOrderDetail): string | null {
  switch (order.sandbox.next_step) {
    case "send":
      return order.sandbox.scenario === "cutoff"
        ? "Held until the supplier's cutoff ends. It is sent by itself in about two minutes."
        : "Waiting for the queue worker to send it. This normally takes a few seconds.";
    case "answer":
      return "Sent. The supplier has not given its final answer yet; it comes by itself in a minute or two.";
    case "refund":
      return "Failed. The money goes back to the test balance by itself in a minute or two.";
    default:
      return order.delivery_status === "processing" ? "Being sent now." : null;
  }
}

interface Props {
  orderId: number;
  onClose: () => void;
}

export default function SandboxOrderView({ orderId, onClose }: Props) {
  const query = useListQuery(`sandbox-order-${orderId}`, () => getSandboxOrder(orderId));
  const order = query.data;
  const { mutate, refresh } = query;
  const waiting = order ? waitingText(order) : null;
  const error = listErrorMessage(query.error, "Could not load this test order.");

  const [modal, setModal] = useState<"replay" | "delivered" | "failed" | null>(null);
  const [busy, setBusy] = useState(false);
  const { ask, confirmDialog } = useConfirm();

  const isWaiting = waiting !== null;
  useEffect(() => {
    if (!isWaiting) return;
    const timer = setInterval(() => void refresh(), REFRESH_MS);
    return () => clearInterval(timer);
  }, [isWaiting, refresh]);

  const show = (updated: SandboxOrderDetail) => {
    mutate(() => updated);
    setModal(null);
  };

  async function run(action: () => Promise<SandboxOrderDetail>, failed: string) {
    setBusy(true);
    try {
      show(await action());
    } catch (err) {
      notify.error(failed, err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setBusy(false);
    }
  }

  function askDelete() {
    ask({
      title: "Delete this test order?",
      body: "Its delivery log goes with it. The test balance stays as it is now.",
      confirmLabel: "Delete",
      danger: true,
      onConfirm: async () => {
        try {
          await deleteSandboxOrder(orderId);
          notify.success("Test order deleted");
          onClose();
        } catch (err) {
          notify.error("Could not delete it", err instanceof ApiError ? err.message : "Action failed.");
        }
      },
    });
  }

  const compensated = order?.wallet_refunded ?? false;
  const canReplay = order !== null && !compensated && order.sandbox.next_step === null && ["failed", "needs_review", "partially_delivered"].includes(order.delivery_status);
  const refundSen = order?.compensable && order.wallet_reseller ? (order.compensation_preview?.total_sen ?? null) : null;

  return (
    <div>
      <button type="button" onClick={onClose} className="mb-4 text-sm text-ink-muted hover:text-ink">
        ← Back to test orders
      </button>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {!order && !error && <p className="text-sm text-ink-muted">Loading…</p>}

      {order && (
        <>
          <div className="mb-6">
            <div className="flex flex-wrap items-start justify-between gap-4">
              <div>
                <h1 className="text-page-title font-semibold text-ink">{order.order_number}</h1>
                <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-muted">
                  <StatusText severity={deliveryStatusSeverity[order.delivery_status]}>{order.delivery_status.replaceAll("_", " ")}</StatusText>
                  <span>Playing: {scenarioLabel(order.sandbox.scenario)}</span>
                  <span>{formatDateTime(order.created_at)}</span>
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-3">
                {order.sandbox.next_step !== null && (
                  <Button size="small" disabled={busy} onClick={() => void run(() => advanceSandboxOrder(orderId), "Could not continue")}>
                    Continue now
                  </Button>
                )}
                {canReplay && (
                  <Button size="small" onClick={() => setModal("replay")}>
                    Send again…
                  </Button>
                )}
                {order.delivery_status === "needs_review" && (
                  <>
                    {!order.is_combo && (
                      <Button size="small" variant="outlined" onClick={() => setModal("delivered")}>
                        Mark as delivered…
                      </Button>
                    )}
                    <Button size="small" variant="outlined" onClick={() => setModal("failed")}>
                      Confirm failed…
                    </Button>
                  </>
                )}
                {refundSen !== null && order.sandbox.next_step === null && (
                  <Button size="small" variant="outlined" disabled={busy} onClick={() => void run(() => refundSandboxOrder(orderId), "Could not refund")}>
                    Refund {formatRm(refundSen)} to test balance
                  </Button>
                )}
                <Button size="small" variant="outlined" onClick={askDelete}>
                  Delete
                </Button>
              </div>
            </div>

            {waiting && <p className="mt-4 rounded-lg bg-info-surface px-4 py-3 text-sm text-info-ink">{waiting}</p>}
            {order.delivery_status === "needs_review" && <NeedsReviewBanner order={order} sandbox />}
            <RefundInformationCards order={order} />
          </div>

          <OrderDetailCards order={order} />
          <ComboLegBreakdown legs={order.delivery_legs} attempts={order.resend_attempts} costVsCheckout={order.cost_vs_checkout} />
          <DeliveryLogsTable order={order} attempts={order.resend_attempts} />

          <ReplaySandboxOrderModal isOpen={modal === "replay"} onClose={() => setModal(null)} order={order} onReplayed={show} />
          <MarkDeliveredModal isOpen={modal === "delivered"} onClose={() => setModal(null)} order={order} onConfirmed={(o) => show(o as SandboxOrderDetail)} sandbox />
          <ConfirmFailedModal isOpen={modal === "failed"} onClose={() => setModal(null)} order={order} onConfirmed={(o) => show(o as SandboxOrderDetail)} sandbox />
        </>
      )}
      {confirmDialog}
    </div>
  );
}
