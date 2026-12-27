"use client";

/**
 * SET-7/SET-11 — see backend/app/Http/Controllers/Middleware/PaymentMethodController.php
 * and the create_payment_methods_table migration's doc comment for why
 * this is admin-curated (activation is a manual action gated on a real
 * CHIP smoke test, not synced from any API) and why it lives under
 * /middleware. All channels seed `is_active = false` — admin confirms
 * each one via "Test" (fires a real, harmless payment request) first.
 */

import React, { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import { Button } from "@/components/ui/button";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type PaymentMethod,
  listPaymentMethods,
  updatePaymentMethodStatus,
  updatePaymentMethodFee,
  updatePaymentMethodWindow,
  updatePaymentMethodSurfaces,
  testPaymentMethod,
  previewPaymentMethod,
  feeLimitsSummary,
  PAYMENT_SURFACES,
  type PaymentSurfaceField,
} from "@/lib/payment-methods";
import { Switch } from "@/components/ui/switch";

/**
 * Remounted via `key` (same fresh-mount-per-row reasoning as
 * /admin/games's MarkupCell) whenever the server-side rate changes, so
 * the inputs always start from the latest saved value. The minimum order
 * (ADR-022 2026-12-11 PayLater addendum, decision 6) is in RM, on the price
 * after discounts and before the fee; 0 = none.
 */
function FeeCell({
  method,
  onUpdate,
}: {
  method: PaymentMethod;
  onUpdate: (percentageRate: number, flatFeeMinor: number, minOrderMinor: number) => Promise<void>;
}) {
  const [percentage, setPercentage] = useState(method.percentage_rate);
  const [flatSen, setFlatSen] = useState(String(method.flat_fee_minor));
  const [minRm, setMinRm] = useState((method.min_order_minor / 100).toFixed(2));
  const currencyLabel = method.currency === "MYR" ? "RM" : method.currency;
  const limits = feeLimitsSummary(method);
  const [saving, setSaving] = useState(false);

  async function handleUpdate() {
    const percentageRate = parseFloat(percentage);
    const flatFeeMinor = parseInt(flatSen, 10);
    const minOrderMinor = Math.round(parseFloat(minRm) * 100);
    if (!Number.isFinite(percentageRate) || percentageRate < 0) return;
    if (!Number.isFinite(flatFeeMinor) || flatFeeMinor < 0) return;
    if (!Number.isFinite(minOrderMinor) || minOrderMinor < 0) return;

    setSaving(true);
    try {
      await onUpdate(percentageRate, flatFeeMinor, minOrderMinor);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex items-center gap-1.5">
      <div className="relative">
        <input
          type="text"
          value={percentage}
          onChange={(e) => setPercentage(e.target.value)}
          className="h-9 w-16 rounded-lg border border-border-control bg-surface px-2 pr-4 text-sm text-ink"
        />
        <span className="pointer-events-none absolute right-1.5 top-1/2 -translate-y-1/2 text-xs text-ink-subtle">%</span>
      </div>
      <span className="text-xs text-ink-subtle">+</span>
      <div className="relative">
        <span className="pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-xs text-ink-subtle">¢</span>
        <input
          type="text"
          value={flatSen}
          onChange={(e) => setFlatSen(e.target.value)}
          className="h-9 w-16 rounded-lg border border-border-control bg-surface pl-4 pr-2 text-sm text-ink"
        />
      </div>
      <label className="ml-2 flex items-center gap-1 text-xs text-ink-subtle" title="Minimum order, after discounts and before the fee. 0 = no minimum.">
        Min {currencyLabel}
        <input
          type="text"
          inputMode="decimal"
          aria-label={`${method.label}: minimum order in ${currencyLabel}`}
          value={minRm}
          onChange={(e) => setMinRm(e.target.value)}
          className="h-9 w-16 rounded-lg border border-border-control bg-surface px-2 text-sm text-ink"
        />
      </label>
      <Button size="small" disabled={saving} onClick={handleUpdate}>
        {saving ? "…" : "Save"}
      </Button>
      {limits && <span className="ml-2 text-theme-xs text-ink-subtle">{limits}</span>}
    </div>
  );
}

/**
 * ADR-022 2026-12-14 second addendum, decision 1: the payment window
 * (5–120 minutes) and, for a method shown as our own QR, the QR's life in
 * seconds, which must end before the window. Empty QR = not a QR method.
 */
function WindowCell({
  method,
  onUpdate,
}: {
  method: PaymentMethod;
  onUpdate: (payableMinutes: number, qrLifetimeSeconds: number | null) => Promise<void>;
}) {
  const [minutes, setMinutes] = useState(String(method.payable_minutes));
  const [qrSeconds, setQrSeconds] = useState(method.qr_lifetime_seconds === null ? "" : String(method.qr_lifetime_seconds));
  const [saving, setSaving] = useState(false);

  async function handleUpdate() {
    const payableMinutes = parseInt(minutes, 10);
    const qrLifetimeSeconds = qrSeconds.trim() === "" ? null : parseInt(qrSeconds, 10);
    if (!Number.isFinite(payableMinutes)) return;
    if (qrLifetimeSeconds !== null && !Number.isFinite(qrLifetimeSeconds)) return;

    setSaving(true);
    try {
      await onUpdate(payableMinutes, qrLifetimeSeconds);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex items-center gap-1.5">
      <label className="flex items-center gap-1 text-xs text-ink-subtle" title="How long the customer has to pay, 5–120 minutes.">
        <input
          type="text"
          inputMode="numeric"
          aria-label={`${method.label}: payment window in minutes`}
          value={minutes}
          onChange={(e) => setMinutes(e.target.value)}
          className="h-9 w-12 rounded-lg border border-border-control bg-surface px-2 text-sm text-ink"
        />
        min
      </label>
      <label className="ml-2 flex items-center gap-1 text-xs text-ink-subtle" title="Our own QR's life in seconds, 60–1800, ending before the window. Empty = not a QR method.">
        QR
        <input
          type="text"
          inputMode="numeric"
          aria-label={`${method.label}: QR life in seconds`}
          value={qrSeconds}
          placeholder="—"
          onChange={(e) => setQrSeconds(e.target.value)}
          className="h-9 w-14 rounded-lg border border-border-control bg-surface px-2 text-sm text-ink"
        />
        s
      </label>
      <Button size="small" disabled={saving} onClick={handleUpdate}>
        {saving ? "…" : "Save"}
      </Button>
    </div>
  );
}

export default function PaymentMethodsPage() {
  const router = useRouter();
  const session = useClientSession();

  const [category, setCategory] = useState<string>("all");
  const [testingId, setTestingId] = useState<number | null>(null);
  const [previewingId, setPreviewingId] = useState<number | null>(null);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // One list, filtered here: the category buttons come from the methods that exist, named by
  // the backend (ADR-022 2026-12-11 PayLater addendum, decision 10), never a hardcoded list.
  const list = useListQuery(session ? "methods" : null, () => listPaymentMethods());
  const allMethods = list.data;
  const methods = category === "all" ? allMethods : allMethods?.filter((m) => m.category === category);
  const categories = [...new Map((allMethods ?? []).map((m) => [m.category, m.category_label])).entries()];
  const error = listErrorMessage(list.error, "Could not load payment methods.");

  async function handleToggleStatus(method: PaymentMethod) {
    if (!session) return;
    try {
      await updatePaymentMethodStatus(method.id, !method.is_active);
      notify.success(method.is_active ? "Payment method deactivated" : "Payment method activated");
      // Switching a method on turns its row on another gateway off (ADR-022 Curlec addendum, decision 3).
      list.reload();
    } catch (err) {
      notify.error("Could not update status", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleUpdateFee(method: PaymentMethod, percentageRate: number, flatFeeMinor: number, minOrderMinor: number) {
    if (!session) return;
    try {
      const updated = await updatePaymentMethodFee(method.id, percentageRate, flatFeeMinor, minOrderMinor);
      notify.success("Fee updated");
      list.mutate((prev) => prev.map((m) => (m.id === method.id ? { ...m, ...updated } : m)));
    } catch (err) {
      notify.error("Could not update fee", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleUpdateWindow(method: PaymentMethod, payableMinutes: number, qrLifetimeSeconds: number | null) {
    if (!session) return;
    try {
      const updated = await updatePaymentMethodWindow(method.id, payableMinutes, qrLifetimeSeconds);
      notify.success("Payment window updated");
      list.mutate((prev) => prev.map((m) => (m.id === method.id ? { ...m, ...updated } : m)));
    } catch (err) {
      notify.error("Could not update the payment window", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleToggleSurface(method: PaymentMethod, field: PaymentSurfaceField) {
    if (!session) return;
    try {
      const updated = await updatePaymentMethodSurfaces(method.id, {
        offered_storefront: method.offered_storefront,
        offered_membership: method.offered_membership,
        offered_reseller_topup: method.offered_reseller_topup,
        [field]: !method[field],
      });
      notify.success("Offered-on updated", method.label);
      list.mutate((prev) => prev.map((m) => (m.id === method.id ? { ...m, ...updated } : m)));
    } catch (err) {
      notify.error("Could not update where it is offered", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleTest(method: PaymentMethod) {
    if (!session) return;
    setTestingId(method.id);
    try {
      const updated = await testPaymentMethod(method.id);
      // A failed channel test still answers 200; the outcome is in last_test_result.
      if (updated.last_test_result === "success") notify.success("Test passed", method.label);
      else notify.warn("Test failed", updated.last_test_result ?? method.label);
      list.mutate((prev) => prev.map((m) => (m.id === method.id ? { ...m, ...updated } : m)));
    } catch (err) {
      notify.error("Could not test channel", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setTestingId(null);
    }
  }

  async function handlePreview(method: PaymentMethod) {
    if (!session) return;
    // Opened before the request, so the browser does not block it as a pop-up.
    const tab = window.open("about:blank", "_blank");
    setPreviewingId(method.id);
    try {
      const { url } = await previewPaymentMethod(method.id);
      if (tab) tab.location.href = url;
      else notify.warn("Allow pop-ups to open the payment page", url);
    } catch (err) {
      tab?.close();
      notify.error("Could not open the payment page", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setPreviewingId(null);
    }
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-page-title font-semibold text-ink">Payment Methods</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Per-channel activation, where each channel is offered, and fee rates (SET-7/SET-11). Every channel starts
          inactive — confirm it actually works with &quot;Test&quot; before turning it on for checkout.
        </p>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="mb-4 flex flex-wrap gap-2">
        {[["all", "All"], ...categories].map(([c, label]) => (
          <button
            key={c}
            onClick={() => setCategory(c)}
            className={`whitespace-nowrap rounded-lg px-3 py-1.5 text-sm ${category === c ? "bg-cyan-600 text-on-cyan" : "bg-subtle text-ink-muted"}`}
          >
            {label}
          </button>
        ))}
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={methods ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Active</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Channel</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Offered on</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Fee</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Payment window</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Last Test</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const method = item as unknown as PaymentMethod;

                    return (
                      <DataTableRow key={method.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Switch checked={method.is_active} onChange={() => handleToggleStatus(method)} />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <span className="font-medium text-ink">{method.label}</span>
                          <br />
                          <span className="text-theme-xs text-ink-subtle">{method.channel_code} · {method.gateway} · {method.currency}</span>
                          {method.is_active && method.down_since !== null && (
                            <p role="status" className="mt-1 max-w-56 text-theme-xs text-danger-ink">
                              Down since {new Date(method.down_since).toLocaleString("en-MY", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit", timeZone: "Asia/Kuala_Lumpur" })}. Hidden from customers, checked every 15 minutes, and back by itself.
                            </p>
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex flex-col gap-1.5">
                            {PAYMENT_SURFACES.map(({ field, label }) => {
                              // Decision 9: a QR method is offered on the storefront only, whatever the switch says.
                              const qrOnly = method.qr_lifetime_seconds !== null && field !== "offered_storefront";
                              return (
                                <label key={field} className="flex items-center gap-2 whitespace-nowrap text-theme-xs text-ink-muted">
                                  <Switch
                                    checked={method[field] && !qrOnly}
                                    disabled={qrOnly}
                                    onChange={() => handleToggleSurface(method, field)}
                                    ariaLabel={`${method.label}: offered on ${label}`}
                                  />
                                  {label}
                                  {qrOnly && <span className="text-ink-subtle">(QR: storefront only)</span>}
                                </label>
                              );
                            })}
                          </div>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <FeeCell
                            key={`${method.id}-${method.percentage_rate}-${method.flat_fee_minor}-${method.min_order_minor}`}
                            method={method}
                            onUpdate={(percentageRate, flatFeeMinor, minOrderMinor) => handleUpdateFee(method, percentageRate, flatFeeMinor, minOrderMinor)}
                          />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <WindowCell
                            key={`${method.id}-${method.payable_minutes}-${method.qr_lifetime_seconds}`}
                            method={method}
                            onUpdate={(payableMinutes, qrLifetimeSeconds) => handleUpdateWindow(method, payableMinutes, qrLifetimeSeconds)}
                          />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {method.last_test_result ? (
                            <span className={method.last_test_result === "success" ? "text-success-ink" : "text-danger-ink"}>
                              {method.last_test_result}
                            </span>
                          ) : (
                            "Not tested yet"
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex gap-2">
                            <Button size="small" variant="outlined" disabled={testingId === method.id} onClick={() => handleTest(method)}>
                              {testingId === method.id ? "Testing…" : "Test"}
                            </Button>
                            <Button size="small" variant="text" disabled={previewingId === method.id} onClick={() => handlePreview(method)}>
                              {previewingId === method.id ? "Opening…" : "Open payment page"}
                            </Button>
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {methods?.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No channels in this category.</p>
          )}
        </div>
      </div>
    </div>
  );
}
