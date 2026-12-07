"use client";

import { useEffect, useState } from "react";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogHeaderActions,
  DialogClose,
  DialogTitle,
  DialogContent,
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { SimpleSelect } from "@/components/ui/select";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { getResendOptions, hasLateSupplierSuccess, resendOrderDelivery, validatePlayerForResend, type OrderDetail, type ResendOption } from "@/lib/orders";
import { getSandboxResendOptions, resendSandboxOrderDelivery } from "@/lib/sandboxOrders";

interface ResendDeliveryModalProps {
  isOpen: boolean;
  onClose: () => void;
  onResent: () => void;
  order: OrderDetail;
  /**
   * ADR-018 decision #5/#8: this modal is shared between /admin/orders
   * and /middleware/sandbox — sandbox mode swaps the target endpoint
   * and adds the outcome picker (simulate success, or failure with a
   * canned error) that FakeSupplierAdapter needs. Everything else
   * (package picker, live cost reconciliation, player-ID re-validation
   * gate) behaves identically in both contexts.
   */
  sandbox?: boolean;
}

function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

/**
 * ADR-017, merged with ORD-7's original plain retry (founder feedback,
 * 2026-07-27 — two separate buttons for "fix a failed delivery" was
 * more confusing than useful). The package picker **defaults to the
 * order's own package** — submitting with no change reproduces the
 * old "Retry Delivery" behavior exactly, just routed through the
 * richer resend flow (same Game only, decision #1; live cost-price
 * reconciliation, decision #3; optional Player ID re-validation,
 * decision #6). Renders as a child of <Modal>, which unmounts while
 * closed — fresh state every open, same convention as CreateValidatorModal.
 */
function ResendDeliveryFields({ onClose, onResent, order, sandbox }: Omit<ResendDeliveryModalProps, "isOpen">) {
  const [packages, setPackages] = useState<ResendOption[] | null>(null);
  const [packagesError, setPackagesError] = useState<string | null>(null);
  const [packageId, setPackageId] = useState<number | null>(null);
  const [note, setNote] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // ADR-102 decision 3 — mandatory free-text reason, required when the
  // backend's own scoped rule (Order::resendUnsafeToOverride()) says
  // so: non-combo orders only from needs_review (a Failed order is
  // never futile — decision 9 always regenerates its reference). ADR-
  // 105 adds a second trigger, a loss on any basis (`wouldSellBelowCost`,
  // from the backend's preview) — same field, a different reason.
  const [overrideReason, setOverrideReason] = useState("");

  // ADR-102 decision 10 — optional correction to a customer-typo'd
  // Player ID/Server ID (Context point 7: today the only fix for a
  // wrong-ID failure is Issue Voucher + a brand new customer-placed
  // order). Blank means "no correction" for both — kept separate from
  // `note`/`overrideReason` since these actually change what's sent to
  // the supplier, not just the audit trail.
  const [playerIdCorrection, setPlayerIdCorrection] = useState("");
  const [serverIdCorrection, setServerIdCorrection] = useState("");

  // ADR-018 decision #5: only meaningful in sandbox mode — the admin
  // picks what FakeSupplierAdapter should return this attempt.
  const [simulateSuccess, setSimulateSuccess] = useState(true);
  const [errorCode, setErrorCode] = useState("");
  const [errorMessage, setErrorMessage] = useState("");

  const [verifying, setVerifying] = useState(false);
  const [verifyResult, setVerifyResult] = useState<"valid" | "invalid" | null>(null);

  const gameId = order.game?.id ?? null;
  const originalPackageId = order.package?.id ?? null;
  const requiresPlayerValidation = Boolean(order.game?.player_validator_enabled && order.game?.player_validator_profile_id);

  // ADR-105 2026-10-06 decision 15 — the backend lists the game's active
  // packages, each with OrderResendService::preflight()'s impact.
  useEffect(() => {
    if (!gameId) return;
    (sandbox ? getSandboxResendOptions : getResendOptions)(order.id)
      .then((active) => {
        setPackages(active);
        // Default to the order's own package — a same-package submit
        // is the "just retry" case; the order's own package is
        // deliberately not present in `active` when it was
        // deactivated since the order failed (decision #1's own
        // active-package guard), in which case this leaves packageId
        // unset and the "original package no longer active" notice
        // below prompts the admin to pick a replacement instead.
        if (originalPackageId !== null && active.some((p) => p.id === originalPackageId)) {
          setPackageId(originalPackageId);
        }
      })
      .catch((err) => setPackagesError(err instanceof ApiError ? err.message : "Could not load packages for this game."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [gameId]);

  const selectedPackage = packages?.find((p) => p.id === packageId) ?? null;
  const isSamePackage = packageId !== null && packageId === originalPackageId;
  const originalPackageNoLongerActive = packages !== null && originalPackageId !== null && !packages.some((p) => p.id === originalPackageId);

  // ADR-105 2026-10-06 decision 12 — the backend's own figures for this
  // package; nothing is re-derived here (a TypeScript copy of the
  // formula had already drifted from the backend once).
  const impact = selectedPackage?.impact ?? null;
  const wouldSellBelowCost = Boolean(impact?.override_required);
  const blockedReason = impact?.blocked_reason ?? null;
  const overrideRequired = order.resend_unsafe_to_override || wouldSellBelowCost;

  // ADR-102 decision 10 — the effective (possibly corrected) Player/
  // Server ID this resend will actually validate against and submit —
  // mirrors OrderResendService::resend()'s own "blank = no correction"
  // rule exactly, so what the admin sees verified here is what the
  // backend re-validates at attempt time.
  const effectivePlayerId = playerIdCorrection.trim() || order.player_id;
  const effectiveServerId = serverIdCorrection.trim() !== "" ? serverIdCorrection.trim() : order.server_id;

  async function handleVerify() {
    if (!gameId) return;
    setVerifying(true);
    setVerifyResult(null);
    setError(null);
    try {
      const result = await validatePlayerForResend(gameId, effectivePlayerId, effectiveServerId);
      setVerifyResult(result.status === "valid" ? "valid" : "invalid");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not verify this Player ID.");
    } finally {
      setVerifying(false);
    }
  }

  const blockedOnValidation = requiresPlayerValidation && verifyResult !== "valid";
  const canSubmit =
    packageId !== null && blockedReason === null && !blockedOnValidation && !submitting && (!overrideRequired || overrideReason.trim() !== "");

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (!packageId) return;
    setSubmitting(true);
    setError(null);
    try {
      if (sandbox) {
        await resendSandboxOrderDelivery(order.id, {
          package_id: packageId,
          note: note.trim() || undefined,
          override_reason: overrideReason.trim() || undefined,
          simulate_success: simulateSuccess,
          error_code: !simulateSuccess ? errorCode.trim() || undefined : undefined,
          error_message: !simulateSuccess ? errorMessage.trim() || undefined : undefined,
        });
      } else {
        await resendOrderDelivery(order.id, {
          package_id: packageId,
          note: note.trim() || undefined,
          override_reason: overrideReason.trim() || undefined,
          player_id: playerIdCorrection.trim() || undefined,
          server_id: serverIdCorrection.trim() || undefined,
        });
      }
      onResent();
      onClose();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not queue the resend.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <>
      <p className="mb-5 text-sm text-ink-muted">
        Defaults to resending the same package this order already has — change the selection below only if you want to
        deliver a different package from the same game (<span className="font-medium">{order.game?.name ?? "—"}</span>).
        Any cost difference is absorbed by the platform and recorded at the supplier&apos;s real charge, never re-charged to the customer.
      </p>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {error}
        </p>
      )}
      {packagesError && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {packagesError}
        </p>
      )}
      {hasLateSupplierSuccess(order) && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          The supplier reported success for this order after it failed. Check with the supplier and the customer first:
          the credit may already be delivered.
        </p>
      )}
      {originalPackageNoLongerActive && (
        <p className="mb-4 rounded-lg bg-warning-surface px-3 py-2 text-sm text-warning-ink">
          This order&apos;s original package is no longer active — choose a replacement package below.
        </p>
      )}
      {blockedReason && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {blockedReason}
        </p>
      )}
      {wouldSellBelowCost && impact && !blockedReason && (
        // ADR-105 decision 11 — a genuine loss on any basis, distinct
        // from ADR-102's "unlikely to help" warning below: this one is
        // about money, not futility, so it gets its own copy and tone.
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          This resend would record a platform loss of {formatRm(Math.abs(impact.platform_profit))} — this package&apos;s catalog cost
          now exceeds what was actually collected for this order. Provide a reason below to proceed anyway and accept the loss.
        </p>
      )}
      {order.resend_unsafe_to_override && (
        // ADR-104 decision 3 — same "review" semantic as NeedsReviewBanner's
        // matching copy, not "warning".
        <p className="mb-4 rounded-lg bg-review-surface px-3 py-2 text-sm text-review-ink">
          Resending is unlikely to change this outcome — the supplier already recorded a final result for this reference. A
          package swap does not escape this either. Provide a reason below to override and resend anyway.
        </p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <Label htmlFor="resend_package">Package</Label>
          {packages === null ? (
            <p className="text-sm text-ink-muted">Loading packages…</p>
          ) : (
            <SimpleSelect
              id="resend_package"
              value={packageId !== null ? String(packageId) : ""}
              onChange={(value) => setPackageId(value ? Number(value) : null)}
              options={[
                { value: "", label: "Select a package…" },
                // ADR-105 decision 5 — the supplier ref is what
                // actually distinguishes two same-named packages (e.g.
                // PUBGG_60_PG1 vs PG2) that a cost-only label can't;
                // without it an admin has to guess which is which.
                ...packages.map((p) => ({
                  value: String(p.id),
                  label: `${p.name} — ${p.supplier_package_ref ?? "—"} — ${formatRm(p.impact.cost_price)}${p.impact.blocked_reason ? " — unavailable" : ""}`,
                })),
              ]}
            />
          )}
        </div>

        {selectedPackage && impact && !blockedReason && (
          // ADR-105 2026-10-06 decisions 9-10 — the backend's figures:
          // the affiliate's share stays as checkout set it, the
          // platform takes what is left after this package's catalog cost (an
          // estimate; the real charge is known only after delivery).
          <div className="rounded-lg bg-subtle px-3 py-2 text-sm space-y-1">
            <div className="flex justify-between text-ink-muted">
              {/* ADR-105 2026-10-06 decision 13 — a resend moves cost_price to the package it sent. */}
              <span>Current cost on this order</span>
              <span>{formatRm(order.cost_price)}</span>
            </div>
            <div className="flex justify-between text-ink-muted">
              <span>Estimated cost (catalog, from the last price sync)</span>
              <span>{formatRm(impact.cost_price)}</span>
            </div>
            {impact.affiliate_profit !== 0 && (
              <div className="flex justify-between text-ink-muted">
                <span>Affiliate profit (unchanged)</span>
                <span>{formatRm(impact.affiliate_profit)}</span>
              </div>
            )}
            <div
              className={`flex justify-between font-medium ${impact.platform_profit < 0 ? "text-danger-ink" : "text-ink"}`}
            >
              <span>Estimated platform profit (this attempt)</span>
              <span>{impact.platform_profit < 0 ? formatRm(impact.platform_profit) : `+${formatRm(impact.platform_profit)}`}</span>
            </div>
            <div
              className={`flex justify-between font-medium ${impact.platform_profit < order.platform_profit ? "text-danger-ink" : impact.platform_profit > order.platform_profit ? "text-success-ink" : "text-ink-muted"}`}
            >
              <span>Change vs expected ({formatRm(order.platform_profit)})</span>
              <span>
                {impact.platform_profit - order.platform_profit >= 0 ? "+" : ""}
                {formatRm(impact.platform_profit - order.platform_profit)}
              </span>
            </div>
          </div>
        )}

        {/* ADR-102 decision 10 — closes the "a wrong-ID failure can only be resolved by Issue Voucher + a brand new customer-placed order" gap. Available regardless of whether this game requires validation — a typo'd ID can cause a plain supplier rejection too. */}
        <div className="rounded-lg border border-border p-3">
          <Label>{order.customer_login ? "Login Correction (Optional)" : "Player ID / Server ID Correction (Optional)"}</Label>
          <p className="mb-2 text-sm text-ink-muted">
            Currently on this order: <span className="font-medium">{order.player_id}</span>
            {order.server_id ? ` / ${order.server_id}` : ""}. Leave blank to resend unchanged.
          </p>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Input
              aria-label="Corrected Player ID"
              placeholder={order.customer_login ? "Corrected login (e.g. email)" : "Corrected Player ID"}
              value={playerIdCorrection}
              onChange={(e) => {
                setPlayerIdCorrection(e.target.value);
                setVerifyResult(null);
              }}
            />
            {/* ADR-125 decision 43: a login order corrects its identifier only; it never takes a Server ID. */}
            {!order.customer_login && (
              <Input
                aria-label="Corrected Server ID"
                placeholder="Corrected Server ID"
                value={serverIdCorrection}
                onChange={(e) => {
                  setServerIdCorrection(e.target.value);
                  setVerifyResult(null);
                }}
              />
            )}
          </div>
        </div>

        {requiresPlayerValidation && (
          <div className="rounded-lg border border-border p-3">
            <p className="mb-2 text-sm text-ink-muted">
              This game requires Player ID validation before resending — Player ID{" "}
              <span className="font-medium">{effectivePlayerId}</span>
              {effectiveServerId ? ` / Server ${effectiveServerId}` : ""}.
            </p>
            <div className="flex items-center gap-3">
              <Button type="button" size="small" variant="outlined" onClick={handleVerify} disabled={verifying}>
                {verifying ? "Verifying…" : "Verify Player ID"}
              </Button>
              {verifyResult === "valid" && <span className="text-sm text-success-ink">Verified</span>}
              {verifyResult === "invalid" && <span className="text-sm text-danger-ink">Not valid — cannot resend</span>}
            </div>
          </div>
        )}

        {sandbox && (
          <div className="rounded-lg border border-border p-3">
            <Label>Simulated Outcome (sandbox only)</Label>
            <div className="mt-1 flex gap-2">
              <button
                type="button"
                onClick={() => setSimulateSuccess(true)}
                className={`rounded-lg px-3 py-1.5 text-sm ${simulateSuccess ? "bg-success-surface text-success-ink" : "bg-subtle text-ink-muted"}`}
              >
                Simulate Success
              </button>
              <button
                type="button"
                onClick={() => setSimulateSuccess(false)}
                className={`rounded-lg px-3 py-1.5 text-sm ${!simulateSuccess ? "bg-danger-surface text-danger-ink" : "bg-subtle text-ink-muted"}`}
              >
                Simulate Failure
              </button>
            </div>

            {!simulateSuccess && (
              <div className="mt-3 space-y-3">
                <div>
                  <Label htmlFor="sandbox_error_code">Error Code (Optional)</Label>
                  <Input id="sandbox_error_code" placeholder="e.g. insufficient_balance, or duplicate_reference to test needs_review (ADR-026)" value={errorCode} onChange={(e) => setErrorCode(e.target.value)} />
                </div>
                <div>
                  <Label htmlFor="sandbox_error_message">Error Message (Optional)</Label>
                  <Input id="sandbox_error_message" placeholder="e.g. Simulated insufficient supplier balance" value={errorMessage} onChange={(e) => setErrorMessage(e.target.value)} />
                </div>
              </div>
            )}
          </div>
        )}

        <div>
          <Label htmlFor="resend_note">Note (Optional)</Label>
          <Input id="resend_note" placeholder="e.g. Customer requested a bigger pack" value={note} onChange={(e) => setNote(e.target.value)} />
        </div>

        {overrideRequired && (
          <div>
            <Label htmlFor="resend_override_reason">Override Reason (Required)</Label>
            <Input
              id="resend_override_reason"
              placeholder="Why resend anyway?"
              value={overrideReason}
              onChange={(e) => setOverrideReason(e.target.value)}
            />
          </div>
        )}

        <div className="flex items-center justify-end gap-3 pt-2">
          <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
            Cancel
          </Button>
          <Button type="submit" disabled={!canSubmit}>
            {submitting ? (sandbox ? "Submitting…" : "Queuing…") : isSamePackage ? "Retry Delivery" : "Resend Delivery"}
          </Button>
        </div>
      </form>
    </>
  );
}

export default function ResendDeliveryModal({ isOpen, onClose, onResent, order, sandbox }: ResendDeliveryModalProps) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-lg">
            <DialogHeader>
              <DialogTitle>Resend Delivery</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && (
                <ResendDeliveryFields onClose={onClose} onResent={onResent} order={order} sandbox={sandbox} />
              )}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
