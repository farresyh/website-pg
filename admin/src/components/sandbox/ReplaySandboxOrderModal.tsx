"use client";

import { useEffect, useState } from "react";
import Modal from "@/components/common/Modal";
import ScenarioSelect from "@/components/sandbox/ScenarioSelect";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SimpleSelect } from "@/components/ui/select";
import { ApiError } from "@/lib/api-client";
import { formatRm } from "@/lib/money";
import type { ResendOption } from "@/lib/orders";
import { getSandboxResendOptions, replaySandboxOrder, scenariosFor, type SandboxOrderDetail, type SandboxScenario } from "@/lib/sandboxOrders";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  order: SandboxOrderDetail;
  onReplayed: (order: SandboxOrderDetail) => void;
}

function Fields({ onClose, order, onReplayed }: Omit<Props, "isOpen">) {
  const [packages, setPackages] = useState<ResendOption[] | null>(null);
  const [packageId, setPackageId] = useState(String(order.package?.id ?? ""));
  const [scenario, setScenario] = useState<SandboxScenario>("delivered");
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  // A cutoff holds an order before its first send, so it is not one of the choices here.
  const scenarios = scenariosFor({ isCombo: order.is_combo, isReseller: order.wallet_reseller !== null }).filter((s) => s.value !== "cutoff");

  useEffect(() => {
    if (order.is_combo) return;
    getSandboxResendOptions(order.id).then(setPackages).catch(() => setError("Could not load the packages of this game."));
  }, [order.id, order.is_combo]);

  const impact = packages?.find((p) => String(p.id) === packageId)?.impact ?? null;
  const ready = order.is_combo || (impact !== null && impact.blocked_reason === null && (!impact.override_required || reason.trim() !== ""));

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      onReplayed(
        await replaySandboxOrder(order.id, {
          scenario,
          package_id: order.is_combo ? undefined : Number(packageId),
          override_reason: impact?.override_required ? reason.trim() : undefined,
        }),
      );
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not send the test order again.");
      setSubmitting(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      {error && <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>}

      {order.is_combo ? (
        <p className="text-sm text-ink-muted">A combo keeps its package. Only the parts that were not delivered are sent again.</p>
      ) : (
        <div>
          <Label htmlFor="replay_package">Package</Label>
          <SimpleSelect
            id="replay_package"
            value={packages === null ? "" : packageId}
            onChange={setPackageId}
            disabled={packages === null}
            options={[
              { value: "", label: packages === null ? "Loading…" : "Choose a package" },
              ...(packages ?? []).map((p) => ({ value: String(p.id), label: `${p.name}, cost ${formatRm(p.impact.cost_price)}` })),
            ]}
          />
          {impact?.blocked_reason && <p className="mt-1.5 text-theme-xs text-danger-ink">{impact.blocked_reason}</p>}
        </div>
      )}

      {impact?.override_required && (
        <div>
          <Label htmlFor="replay_reason">Reason (required)</Label>
          <Input id="replay_reason" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Why accept the loss" />
          <p className="mt-1.5 text-theme-xs text-ink-muted">
            This package would lose {formatRm(Math.abs(impact.platform_profit))} on this order. A real order asks for a reason here too.
          </p>
        </div>
      )}

      <ScenarioSelect id="replay_scenario" options={scenarios} value={scenario} onChange={setScenario} />

      <div className="flex items-center justify-end gap-3 pt-2">
        <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
          Cancel
        </Button>
        <Button type="submit" disabled={submitting || !ready}>
          {submitting ? "Sending…" : "Send again"}
        </Button>
      </div>
    </form>
  );
}

export default function ReplaySandboxOrderModal({ isOpen, ...rest }: Props) {
  return (
    <Modal open={isOpen} onClose={rest.onClose} title="Send the test order again" size="lg">
      {isOpen && <Fields {...rest} />}
    </Modal>
  );
}
