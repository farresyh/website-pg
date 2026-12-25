"use client";

/**
 * One order, opened from the Orders list: header actions (ORD-7, ADR-017,
 * ADR-026), the cards, the delivery log, and the action dialogs. Split out
 * of `app/admin/orders/page.tsx` (ADR-157).
 *
 * `useOrderDetail` belongs to the page, not to this view: its state must
 * outlive the view, and the page's push listener reports into it.
 */

import { useCallback, useEffect, useRef, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import type { SessionPayload } from "@/lib/auth";
import { formatRm } from "@/lib/money";
import { type OrderDetail, type IssueVoucherResult, getOrder, refundOrderToWallet, retryOrderDelivery } from "@/lib/orders";
import { paidThroughLabel } from "@/lib/payment-methods";
import { getClientSession } from "@/lib/session";
import ResendDeliveryModal from "@/components/orders/ResendDeliveryModal";
import IssueVoucherModal, { isRestoreOnly } from "@/components/orders/IssueVoucherModal";
import MarkDeliveredModal from "@/components/orders/MarkDeliveredModal";
import ConfirmFailedModal from "@/components/orders/ConfirmFailedModal";
import NeedsReviewBanner from "@/components/orders/NeedsReviewBanner";
import LateSupplierResultBanner from "@/components/orders/LateSupplierResultBanner";
import ReopenLateFailureModal from "@/components/orders/ReopenLateFailureModal";
import RefundInformationCards from "@/components/orders/RefundInformationCards";
import OrderDetailCards from "@/components/orders/OrderDetailCards";
import CustomerLoginCard from "@/components/orders/CustomerLoginCard";
import { StatusText, deliveryStatusSeverity, paymentStatusSeverity } from "@/components/orders/StatusText";
import { JokiOrderCard } from "@/components/joki/JokiOrderCard";
import DeliveryLogsTable from "@/components/orders/DeliveryLogsTable";
import ComboLegBreakdown from "@/components/orders/ComboLegBreakdown";
import ManualCheckButtons from "@/components/orders/ManualCheckButtons";
import ManualOrderActions from "@/components/orders/ManualOrderActions";

export function useOrderDetail(session: SessionPayload | null) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const [error, setError] = useState<string | null>(null);
  const [selected, setSelected] = useState<OrderDetail | null>(null);
  const [resendModalOpen, setResendModalOpen] = useState(false);
  const [resendMessage, setResendMessage] = useState<string | null>(null);
  const [voucherModalOpen, setVoucherModalOpen] = useState(false);
  const [markDeliveredModalOpen, setMarkDeliveredModalOpen] = useState(false);
  const [confirmFailedModalOpen, setConfirmFailedModalOpen] = useState(false);
  const [reopenModalOpen, setReopenModalOpen] = useState(false);
  const [reopenLegId, setReopenLegId] = useState<number | undefined>(undefined);
  const [refundingToWallet, setRefundingToWallet] = useState(false);
  // ADR-094 decision 10: a combo order's only working recovery path —
  // resendOrderDelivery() (package-swap) always 422s for a combo
  // (found live, 2026-09-15 smoke test), so combo orders get this
  // direct action instead of ResendDeliveryModal.
  const [retryingDelivery, setRetryingDelivery] = useState(false);
  const [retryMessage, setRetryMessage] = useState<string | null>(null);
  // ADR-102 decision 3 — the mandatory free-text reason required to
  // override a scoped-unsafe Retry (combo path only; the non-combo
  // Resend Delivery modal has its own copy of this field).
  const [retryOverrideReason, setRetryOverrideReason] = useState("");

  async function openOrder(id: number) {
    setSelected(null);
    // Each belongs to the order it was shown or typed for.
    setResendMessage(null);
    setRetryMessage(null);
    setRetryOverrideReason("");
    try {
      setSelected(await getOrder(id));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not load this order.");
    }
  }

  /**
   * ADR-096 — re-fetches the currently open order in place (no
   * flash back to the list, unlike openOrder()'s own setSelected(null)
   * reset) after a manual "Check from Supplier"/"Check from Gateway"
   * applies an outcome. Silent on failure, same as handleResent()'s own
   * background poll — the admin can just click the button again.
   */
  async function refreshSelected() {
    const session = getClientSession();
    if (!session || !selected) return;
    try {
      setSelected(await getOrder(selected.id));
    } catch {
      // Silent — see doc comment above.
    }
  }

  // ADR-047 addendum (2026-09-19) — which order a just-fired queued action
  // (Resend Delivery / Retry Delivery) is waiting on a real outcome for,
  // and which one, so the `admin-orders` push listener below knows which
  // message state to resolve once `OrderStatusUpdated` actually arrives
  // for it. Replaces a bounded client-side poll (Resend Delivery had one;
  // Retry Delivery had none at all — see this ADR's addendum in docs/adr.md).
  const [, setPendingStatusWatch] = useState<{ orderId: number; action: "resend" | "retry" } | null>(null);

  function handleResent() {
    if (!session || !selected) return;
    setResendMessage("Resend queued — waiting for delivery outcome...");
    setPendingStatusWatch({ orderId: selected.id, action: "resend" });
  }

  /**
   * ADR-024 addendum (2026-09-17, restore-only) — `restored_only`
   * branches the success message and local state update: a full-cover
   * order restores its original voucher but mints no new one, so
   * `voucher` stays null and `has_voucher_restored` is what flips
   * (mirroring the backend's own `has_voucher_restored` badge) — that's
   * what hides the button on this same render, not `voucher`.
   */
  function handleVoucherIssued({ restored_only, voucher }: IssueVoucherResult) {
    notify.success(
      restored_only
        ? "Voucher restored"
        : `Voucher ${voucher?.code} issued`,
      restored_only ? "Order fully covered by voucher — no new voucher issued." : undefined,
    );
    setSelected((current) =>
      current
        ? { ...current, voucher, has_voucher_restored: restored_only || current.has_voucher_restored, compensable: false }
        : current,
    );
    // Settlement also moves profit and the paid-with voucher's balance —
    // reload the server's view rather than patching each field here.
    void refreshSelected();
  }

  function handleMarkedDelivered(updated: OrderDetail) {
    notify.success("Delivery confirmed manually", "Ledger profit credited.");
    setSelected(updated);
  }

  function handleReopened(updated: OrderDetail) {
    notify.warn("Order reopened", "Profit reversed and the supplier refund recorded. Resend it or issue a voucher.");
    setSelected(updated);
  }

  function handleConfirmedFailed(updated: OrderDetail) {
    notify.warn(
      updated.delivery_status === "partially_delivered"
        ? "Partially delivered"
        : "Delivery confirmed failed",
      updated.delivery_status === "partially_delivered"
        ? "Compensate the undelivered part below."
        : "Compensation is now available.",
    );
    setSelected(updated);
  }

  async function handleRefundToWallet() {
    const session = getClientSession();
    if (!session || !selected) return;
    setRefundingToWallet(true);
    try {
      const updated = await refundOrderToWallet(selected.id);
      notify.success(
        `Refunded ${formatRm(updated.wallet_refund?.amount ?? 0)}`,
        `To ${updated.wallet_reseller?.business_name}'s wallet.`,
      );
      setSelected(updated);
    } catch (err) {
      notify.stickyError("Refund failed", err instanceof ApiError ? err.message : "Could not refund to wallet.");
    } finally {
      setRefundingToWallet(false);
    }
  }

  /** ADR-094 decision 10 — the plain retry, no package picker (a combo can't swap package anyway). */
  async function handleRetryDelivery() {
    const session = getClientSession();
    if (!session || !selected) return;
    setRetryingDelivery(true);
    setRetryMessage(null);
    try {
      await retryOrderDelivery(selected.id, {
        override_reason: retryOverrideReason.trim() || undefined,
      });
      setRetryOverrideReason("");
      setRetryMessage("Delivery retry queued — waiting for outcome...");
      setPendingStatusWatch({ orderId: selected.id, action: "retry" });
    } catch (err) {
      notify.error("Could not queue the retry", err instanceof ApiError ? err.message : "Retry failed.");
    } finally {
      setRetryingDelivery(false);
    }
  }

  // Read inside the push listener below without re-subscribing every time
  // an admin opens a different order — the effect's own deps intentionally
  // exclude `selected` (see that effect's own comment).
  const selectedRef = useRef(selected);
  useEffect(() => {
    selectedRef.current = selected;
  }, [selected]);

  /**
   * The push listener's half for the open order (ADR-047 addendum, 2026-09-19):
   * when the changed order is the one open, reload it and resolve whichever
   * action is being watched.
   */
  const onStatusUpdated = useCallback((orderNumber: string) => {
    const current = selectedRef.current;
    if (!current || current.order_number !== orderNumber) return;

    getOrder(current.id)
      .then((fresh) => {
        setSelected(fresh);
        setPendingStatusWatch((watch) => {
          if (!watch || watch.orderId !== fresh.id) return watch;
          const outcome =
            fresh.delivery_status === "delivered"
              ? "Delivery succeeded — status updated."
              : fresh.delivery_status === "failed"
                ? "Delivery attempt finished (failed) — see latest Delivery Logs entry below."
                : fresh.delivery_status === "partially_delivered"
                  ? "Delivery finished partially — retry the failed part, or compensate it."
                  : "Delivery status updated.";
          if (watch.action === "resend") setResendMessage(outcome);
          else setRetryMessage(outcome);
          return null;
        });
      })
      .catch(() => {});
  }, []);

  const refreshOpenOrder = useCallback(() => {
    const current = selectedRef.current;
    if (!current) return;
    getOrder(current.id).then(setSelected).catch(() => {});
  }, []);

  // ORD-6 deep-link — Customer Analytics' Order History rows link here
  // as /admin/orders?order={id}. A plain .then()/.catch() chain, not
  // openOrder() (which resets several message states synchronously as
  // its first statements) — calling that directly in an effect body
  // would reintroduce the exact set-state-in-effect pattern this
  // codebase already had a dedicated cleanup pass for.
  const orderIdParam = searchParams.get("order");

  useEffect(() => {
    if (!session || !orderIdParam) return;

    const id = Number(orderIdParam);
    if (!Number.isFinite(id)) return;

    getOrder(id)
      .then(setSelected)
      .catch((err: unknown) => {
        setError(err instanceof ApiError ? err.message : "Could not load this order.");
      });
  }, [session, orderIdParam]);

  function closeOrder() {
    setSelected(null);
    // Drop the deep-link query param too, or navigating "back"
    // would still point at this same order on refresh/re-mount.
    if (orderIdParam) router.replace("/admin/orders");
  }

  return {
    selected,
    error,
    openOrder,
    closeOrder,
    refreshSelected,
    onStatusUpdated,
    refreshOpenOrder,
    resendModalOpen,
    setResendModalOpen,
    resendMessage,
    voucherModalOpen,
    setVoucherModalOpen,
    markDeliveredModalOpen,
    setMarkDeliveredModalOpen,
    confirmFailedModalOpen,
    setConfirmFailedModalOpen,
    reopenModalOpen,
    setReopenModalOpen,
    reopenLegId,
    setReopenLegId,
    refundingToWallet,
    retryingDelivery,
    retryMessage,
    retryOverrideReason,
    setRetryOverrideReason,
    handleResent,
    handleVoucherIssued,
    handleMarkedDelivered,
    handleReopened,
    handleConfirmedFailed,
    handleRefundToWallet,
    handleRetryDelivery,
  };
}

interface Props {
  order: OrderDetail;
  detail: ReturnType<typeof useOrderDetail>;
  session: SessionPayload | null;
}

export default function OrderDetailView({ order: selected, detail, session }: Props) {
  const {
    closeOrder,
    refreshSelected,
    resendModalOpen,
    setResendModalOpen,
    resendMessage,
    voucherModalOpen,
    setVoucherModalOpen,
    markDeliveredModalOpen,
    setMarkDeliveredModalOpen,
    confirmFailedModalOpen,
    setConfirmFailedModalOpen,
    reopenModalOpen,
    setReopenModalOpen,
    reopenLegId,
    setReopenLegId,
    refundingToWallet,
    retryingDelivery,
    retryMessage,
    retryOverrideReason,
    setRetryOverrideReason,
    handleResent,
    handleVoucherIssued,
    handleMarkedDelivered,
    handleReopened,
    handleConfirmedFailed,
    handleRefundToWallet,
    handleRetryDelivery,
  } = detail;

  return (
    <>
    <div>
      <button
          onClick={closeOrder}
        className="mb-4 text-sm text-ink-muted hover:text-ink"
      >
        ← Back to orders
      </button>

      <div className="mb-6">
        {/* ADR-104 PR-2b: header action-bar — every conditional action
            button below (labels/conditions/handlers all byte-for-byte
            unchanged from before this PR) now renders next to the
            title/tags instead of scattered in a row further down the
            page. Pure repositioning, grilled + approved as layout-only —
            no button added/removed/relabeled, no condition touched. */}
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h1 className="text-page-title font-semibold text-ink">{selected.order_number}</h1>
            <p className="mt-1 flex items-center gap-3 text-sm text-ink-muted">
              <StatusText severity={paymentStatusSeverity[selected.payment_status]}>
                payment: {selected.payment_status}
              </StatusText>
              <StatusText severity={deliveryStatusSeverity[selected.delivery_status]}>
                delivery: {selected.delivery_status}
              </StatusText>
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            {/* ADR-017: one action for "fix a failed delivery" — defaults to resending the same package (the old plain "Retry Delivery" behavior), with the option to swap packages inside the modal. A failed or needs_review delivery can be resent (ADR-026 decision 4b) — mirrors the backend guard exactly.
                ADR-094 decision 10 (found live, 2026-09-15): a combo order (`is_combo`) can never swap package — resendOrderDelivery() always 422s for one — so it gets the plain retry action instead, never this modal. */}
            {(selected.delivery_status === "failed" || selected.delivery_status === "needs_review" || selected.delivery_status === "partially_delivered") && (
              <>
                {/* ADR-102 decision 1: hidden once this order is already compensated (voucher issued or wallet refunded) — mirrors the backend's own hard block, so an admin never sees a button that would just 400. */}
                {!selected.voucher && !selected.wallet_refunded && !selected.has_voucher_restored && (
                  selected.is_combo ? (
                    <div className="flex flex-wrap items-center gap-2">
                      {/* ADR-102 decision 3: a combo order still checks the futile flag regardless of failed/needs_review — the plain Retry button requires the same mandatory override reason the Resend Delivery modal collects for a non-combo order. */}
                      {selected.resend_unsafe_to_override && (
                        <Input
                          aria-label="Override reason"
                          placeholder="Reason to override and retry anyway (required)"
                          value={retryOverrideReason}
                          onChange={(e) => setRetryOverrideReason(e.target.value)}
                          className="w-72"
                        />
                      )}
                      {/* ADR-104: outlined, matching the mockup's uniform
                          neutral header-button treatment — same handler/
                          label/disabled logic, appearance only. */}
                      <Button
                        size="small"
                        variant="outlined"
                        disabled={retryingDelivery || (selected.resend_unsafe_to_override && retryOverrideReason.trim() === "")}
                        onClick={handleRetryDelivery}
                      >
                        {retryingDelivery ? "Retrying…" : "Retry Delivery…"}
                      </Button>
                    </div>
                  ) : (
                    <Button size="small" variant="outlined" onClick={() => setResendModalOpen(true)}>
                      Resend Delivery…
                    </Button>
                  )
                )}
                {/* ADR-073 decision 7: a wallet-owned order gets "Refund to Wallet" INSTEAD of "Issue Voucher" — never both. ADR-094 decision 30: shown for a failed or partially delivered order not yet compensated; the label carries the server-computed amount since the click is final. */}
                {selected.compensable && selected.wallet_reseller && (
                  <Button size="small" variant="outlined" disabled={refundingToWallet || !selected.compensation_preview} onClick={handleRefundToWallet}>
                    {refundingToWallet ? "Refunding…" : `Refund ${formatRm(selected.compensation_preview?.total_sen ?? 0)} to Wallet`}
                  </Button>
                )}
                {/* ADR-004/ORD-7: the other resolution path. ADR-094 decision 30: `compensable` (failed or partially delivered, not yet compensated) is the one gate, computed server-side. Restore-only (ADR-024 addendum) when the cash share is RM0.00. */}
                {selected.compensable && !selected.wallet_reseller && (
                  <Button size="small" variant="outlined" onClick={() => setVoucherModalOpen(true)}>
                    {isRestoreOnly(selected) ? "Restore Voucher…" : "Issue Voucher…"}
                  </Button>
                )}
                {/* ADR-026 decision 4a — the one needs_review exit that isn't a retry. ADR-102 decision 1: hidden once already compensated, same reasoning as the Retry/Resend button above. ADR-094's 2026-09-21 addendum decision 24: hidden for any combo order (`delivery_legs.length > 0`) — this action force-sets the WHOLE order Delivered with no per-leg awareness, never safe for a multi-leg entity; a combo resolves outstanding legs via Retry Delivery instead, or the partial-delivery Issue Voucher path once genuinely mixed Delivered+Failed/NeedsReview. */}
                {selected.delivery_status === "needs_review" && !selected.is_combo && !selected.voucher && !selected.wallet_refunded && !selected.is_manual_supplier && (
                  <Button size="small" variant="outlined" onClick={() => setMarkDeliveredModalOpen(true)}>
                    Mark as Delivered…
                  </Button>
                )}
                {/* ADR-026 addendum (2026-09-16) — the other needs_review exit. On a combo it flips the unresolved legs to failed and lands on partially_delivered when a leg did deliver (ADR-094 decision 31). Hidden once already compensated. */}
                {selected.delivery_status === "needs_review" && !selected.voucher && !selected.wallet_refunded && !selected.is_manual_supplier && (
                  <Button size="small" variant="outlined" severity="danger" onClick={() => setConfirmFailedModalOpen(true)}>
                    Confirm Failed…
                  </Button>
                )}
              </>
            )}
            {/* ADR-096 — independent of the failed/needs_review block above:
                a Pending delivery_status/payment_status is an async supplier/
                gateway awaiting confirmation, not a failure needing retry. */}
            {session && <ManualCheckButtons order={selected} onChecked={refreshSelected} />}
            {/* ADR-125 decisions 8/42: a manual supplier's order is confirmed here or in the Manual Queue. */}
            {session && selected.is_manual_supplier && !selected.is_test && (
              <div className="mt-3">
                <ManualOrderActions order={selected} onDone={refreshSelected} />
              </div>
            )}
          </div>
        </div>

        {/* ADR-104 PR-2b: compact summary strip — the same fields already
            shown in the cards below (Customer Details / Game·Package /
            Pricing Details, plus created_at), just surfaced at a glance
            next to the header. No new data, no new fetch, no new field. */}
        <div className="mt-4 grid grid-cols-2 gap-4 rounded-lg border border-border bg-subtle p-4 sm:grid-cols-5">
          <div>
            <p className="text-theme-xs text-ink-muted">Customer</p>
            <p className="text-theme-sm font-medium text-ink">{selected.customer_email}</p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Game · Package</p>
            <p className="text-theme-sm font-medium text-ink">
              {selected.game?.name ?? "—"}
              {selected.package?.name && <span className="text-ink-muted"> · {selected.package.name}</span>}
            </p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Amount</p>
            <p className="text-theme-sm font-medium text-ink">
              {formatRm(selected.final_amount)}
              {selected.payment_method && <span className="text-ink-muted"> · {paidThroughLabel(selected.payment_method, selected.payment_channel_label)}</span>}
            </p>
          </div>
          {/* ADR-104: same derived value OrderDetailCards' "Channel" row
              already computes (wallet_reseller presence — no new data,
              no new logic) surfaced here too for the 5-column strip. */}
          <div>
            <p className="text-theme-xs text-ink-muted">Channel</p>
            <p className="text-theme-sm font-medium text-ink">{selected.wallet_reseller ? "Reseller" : "Direct"}</p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Created</p>
            <p className="text-theme-sm font-medium text-ink">{new Date(selected.created_at).toLocaleString()}</p>
          </div>
        </div>

        {/* ADR-026: the ambiguous-outcome case — cross-reference banner, plus "Mark as Delivered" instead of "Issue Voucher" (decision 4c: voucher issuance is deliberately never available from this state). */}
        {selected.delivery_status === "needs_review" && <NeedsReviewBanner order={selected} />}
        <LateSupplierResultBanner
          order={selected}
          canReopen={session?.role === "super_admin"}
          onReopen={(legId) => {
            setReopenLegId(legId);
            setReopenModalOpen(true);
          }}
        />

        {/* ADR-026 addendum (2026-09-16), renamed by ADR-102 decision 3/5 — server-computed from the persisted error_code (ADR-098's own rc table), never a second hand-copied list here. Text only now — its Retry/Resend button moved into the header action-bar above (PR-2b). */}
        {selected.delivery_retry_unsafe_with_same_reference && (
          <p className="mt-3 text-sm text-warning-ink">
            Resending is unlikely to change this outcome — the supplier already recorded a final result for this reference. A package swap does not escape this either.
          </p>
        )}

        {(resendMessage || retryMessage) && (
          <div className="mt-3 flex flex-wrap items-center gap-3">
            {resendMessage && <span className="text-sm text-ink-muted">{resendMessage}</span>}
            {retryMessage && <span className="text-sm text-ink-muted">{retryMessage}</span>}
          </div>
        )}
        {/* ADR-102 decision 11 — three independent cards (Voucher Used to Pay / Compensation Voucher Issued / Wallet Refund), replacing the old single-line mentions. */}
        <RefundInformationCards order={selected} />
      </div>

      <OrderDetailCards order={selected} />

      {selected.joki && (
        <JokiOrderCard
          key={`joki-${selected.id}`}
          orderId={selected.id}
          joki={selected.joki}
          supplierId={selected.supplier?.id ?? null}
          supplierName={selected.supplier?.name ?? null}
          isPending={selected.delivery_status === "pending" && !selected.is_test}
          onChanged={refreshSelected}
        />
      )}

      <CustomerLoginCard key={selected.id} orderId={selected.id} login={selected.customer_login} canManage={session?.role === "super_admin"} />

      {/* ADR-094 decision 12: empty/no-op for every ordinary order — only a combo order has legs to show. */}
      <ComboLegBreakdown legs={selected.delivery_legs} attempts={selected.resend_attempts} costVsCheckout={selected.cost_vs_checkout} />

      {/* ADR-017 decision #4: chronological delivery history (initial + resends) */}
      <DeliveryLogsTable order={selected} attempts={selected.resend_attempts} />
    </div>

    {session && (
      <>
        <ResendDeliveryModal
          isOpen={resendModalOpen}
          onClose={() => setResendModalOpen(false)}
          onResent={handleResent}
          order={selected}
        />
        <IssueVoucherModal
          isOpen={voucherModalOpen}
          onClose={() => setVoucherModalOpen(false)}
          onIssued={handleVoucherIssued}
          order={selected}
        />
        <MarkDeliveredModal
          isOpen={markDeliveredModalOpen}
          onClose={() => setMarkDeliveredModalOpen(false)}
          onConfirmed={handleMarkedDelivered}
          order={selected}
        />
        <ConfirmFailedModal
          isOpen={confirmFailedModalOpen}
          onClose={() => setConfirmFailedModalOpen(false)}
          onConfirmed={handleConfirmedFailed}
          order={selected}
        />
        <ReopenLateFailureModal
          isOpen={reopenModalOpen}
          onClose={() => setReopenModalOpen(false)}
          onReopened={handleReopened}
          order={selected}
          legId={reopenLegId}
        />
      </>
    )}
    </>
  );
}
