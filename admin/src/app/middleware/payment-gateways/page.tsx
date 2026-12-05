"use client";

/**
 * ADR-110 PR-C — CHIP credential `.env`→DB migration. One card per
 * gateway the backend declares (ADR-022 2026-12-04 addendum, decision
 * 18: each adapter's fields come with it), regardless of whether a
 * `payment_gateways` row exists yet — an unconfigured gateway shows
 * "Not configured" rather than being absent from the screen.
 */

import React, { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { Input } from "@/components/ui/input";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type PaymentGateway,
  listPaymentGateways,
  updatePaymentGateway,
  updateSettlementAlertDays,
} from "@/lib/payment-gateways";
import EditPaymentGatewayModal from "@/components/middleware/payment-gateways/EditPaymentGatewayModal";

function formatDateTime(value: string | null): string {
  return value ? new Date(value).toLocaleString() : "—";
}

/** ADR-022 2026-12-04 addendum, decision 25: past this, the Dashboard and a daily email flag the payment. */
function SettlementAlertDays({ gateway, onSaved }: { gateway: PaymentGateway; onSaved: () => void }) {
  const [days, setDays] = useState(String(gateway.settlement_alert_days));
  const [saving, setSaving] = useState(false);
  const value = Number(days);
  const valid = Number.isInteger(value) && value >= 1 && value <= 60;

  async function save() {
    setSaving(true);
    try {
      await updateSettlementAlertDays(gateway.gateway_key, value);
      notify.success("Saved", `Alert after ${value} day${value === 1 ? "" : "s"} without a settlement.`);
      onSaved();
    } catch (err) {
      notify.error("Could not save", err instanceof ApiError ? err.message : "unknown error");
    } finally {
      setSaving(false);
    }
  }

  return (
    <form
      className="mb-4 flex items-end gap-2"
      onSubmit={(e) => { e.preventDefault(); if (valid) void save(); }}
    >
      <label className="flex-1 text-theme-sm text-ink-muted">
        Alert if not settled after (days)
        <Input
          type="number"
          min={1}
          max={60}
          value={days}
          onChange={(e) => setDays(e.target.value)}
          error={!valid}
          hint={valid ? undefined : "1 to 60"}
          className="mt-1 w-full"
        />
      </label>
      <Button type="submit" size="small" variant="outlined" disabled={!valid || saving || value === gateway.settlement_alert_days}>
        Save
      </Button>
    </form>
  );
}

export default function PaymentGatewaysPage() {
  const router = useRouter();
  const session = useClientSession();

  const [gateways, setGateways] = useState<PaymentGateway[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [editTarget, setEditTarget] = useState<string | null>(null);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const refresh = useCallback(() => {
    listPaymentGateways()
      .then(setGateways)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load payment gateways."));
  }, []);

  useEffect(() => {
    if (!session) return;
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [session]);

  async function handleSave(apiConfig: Record<string, string>) {
    if (!session || !editTarget) return;
    const updated = await updatePaymentGateway(editTarget, apiConfig);
    setEditTarget(null);
    refresh();

    const probe = updated.connection_probe;
    if (probe.connection_ok) notify.success("Credentials saved", "Connection OK.");
    else notify.warn("Saved, but the connection check failed", probe.error ?? "unknown error");
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-page-title font-semibold text-ink">Payment Gateways</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Credentials for each payment gateway (ADR-110 PR-C) — moved off <code>.env</code> so a rotation takes
          effect immediately, no redeploy needed.
        </p>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      {gateways === null && !error && <p className="text-sm text-ink-muted">Loading…</p>}

      <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
        {gateways !== null &&
          gateways.map((gateway) => {
            const key = gateway.gateway_key;

            return (
              <div
                key={key}
                className="rounded-2xl border border-border bg-surface p-5"
              >
                <div className="mb-3 flex items-start justify-between">
                  <p className="text-section-title font-semibold capitalize text-ink">{key}</p>
                  <Tag severity={gateway.has_credentials ? "success" : "secondary"}>
                    {gateway.has_credentials ? "Configured" : "Not configured"}
                  </Tag>
                </div>

                <dl className="mb-4 space-y-1.5 text-theme-sm">
                  {gateway.fields
                    .filter((field) => !field.secret)
                    .map((field) => (
                      <div key={field.key} className="flex justify-between gap-2">
                        <dt className="shrink-0 text-ink-muted">{field.label}</dt>
                        <dd className="truncate text-right text-ink">
                          {gateway.visible_config[field.key] ?? "—"}
                        </dd>
                      </div>
                    ))}
                  <div className="flex justify-between">
                    <dt className="text-ink-muted">Last updated</dt>
                    <dd className="text-ink">{formatDateTime(gateway.updated_at)}</dd>
                  </div>
                </dl>

                <SettlementAlertDays key={gateway.settlement_alert_days} gateway={gateway} onSaved={refresh} />

                <Button size="small" variant="outlined" onClick={() => setEditTarget(key)}>
                  Edit
                </Button>
              </div>
            );
          })}
      </div>

      <EditPaymentGatewayModal
        isOpen={editTarget !== null}
        onClose={() => setEditTarget(null)}
        onSubmit={handleSave}
        gatewayKey={editTarget}
        gateway={editTarget ? gateways?.find((g) => g.gateway_key === editTarget) ?? null : null}
      />
    </div>
  );
}
