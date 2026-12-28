"use client";

/**
 * ADR-084 PR-3 decision 10: admin support-side view/set/rotate/disable of
 * a Reseller's delivery webhook, plus its dead-letter delivery log. The
 * reseller self-manages the same from the portal's API Keys screen; this
 * is the parallel support path. Mirrors ResellerApiKeysModal's shape.
 */

import React, { useEffect, useState } from "react";
import Modal from "@/components/common/Modal";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { CardTable, TD } from "@/components/tables/CardTable";
import { StatusText } from "@/components/orders/StatusText";
import { useConfirm } from "@/components/common/useConfirm";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { notify } from "@/components/ui/toast";
import {
  getResellerWebhook,
  setResellerWebhook,
  rotateResellerWebhookSecret,
  setResellerWebhookActive,
  deleteResellerWebhook,
  listResellerWebhookDeliveries,
  type ResellerRow,
  type ResellerWebhook,
  type ResellerWebhookDelivery,
} from "@/lib/resellers";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  reseller: ResellerRow;
}

const DELIVERY_SEVERITY: Record<ResellerWebhookDelivery["status"], "info" | "success" | "warn" | "danger"> = {
  pending: "info",
  delivered: "success",
  failed: "warn",
  exhausted: "danger",
};

const DELIVERY_LABEL: Record<ResellerWebhookDelivery["status"], string> = {
  pending: "Waiting",
  delivered: "Delivered",
  failed: "Failed, will retry",
  exhausted: "Gave up",
};

function Content({ reseller }: Omit<Props, "isOpen" | "onClose">) {
  const [webhook, setWebhook] = useState<ResellerWebhook | null>(null);
  const [deliveries, setDeliveries] = useState<ResellerWebhookDelivery[]>([]);
  const [loaded, setLoaded] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [url, setUrl] = useState("");
  const [busy, setBusy] = useState(false);
  const [freshSecret, setFreshSecret] = useState<string | null>(null);
  const { ask, confirmDialog } = useConfirm();

  function refresh() {
    return Promise.all([getResellerWebhook(reseller.id), listResellerWebhookDeliveries(reseller.id)])
      .then(([{ webhook: hook }, page]) => {
        setWebhook(hook);
        setUrl(hook?.url ?? "");
        setDeliveries(page.data);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the webhook."))
      .finally(() => setLoaded(true));
  }

  useEffect(() => {
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reseller.id]);

  function run(fn: () => Promise<unknown>, fallback: string, success?: string) {
    setBusy(true);
    return Promise.resolve(fn())
      .then(() => {
        if (success) notify.success(success);
        return refresh();
      })
      .catch((err: unknown) => notify.error(err instanceof ApiError ? err.message : fallback))
      .finally(() => setBusy(false));
  }

  const save = () =>
    run(async () => {
      const { secret } = await setResellerWebhook(reseller.id, url.trim());
      if (secret) setFreshSecret(secret);
    }, "Could not save the address.", "Webhook saved");

  const rotate = () =>
    run(async () => {
      const { secret } = await rotateResellerWebhookSecret(reseller.id);
      setFreshSecret(secret);
    }, "Could not rotate the secret.", "Secret rotated");

  const toggle = () => run(() => setResellerWebhookActive(reseller.id, !webhook!.is_active), "Could not update the webhook.", "Webhook updated");

  const remove = () =>
    run(async () => {
      await deleteResellerWebhook(reseller.id);
      setFreshSecret(null);
    }, "Could not remove the webhook.", "Webhook removed");

  if (!loaded) return <p className="text-sm text-ink-subtle">Loading…</p>;

  return (
    <div className="space-y-6">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      {freshSecret && (
        <div className="space-y-2 rounded-lg border border-warning-ink/30 bg-warning-surface p-4">
          <p className="text-theme-xs font-medium text-warning-ink">
            Copy this signing secret now. It is shown only once. Send it to the reseller privately.
          </p>
          <code className="block break-all rounded-md bg-surface px-3 py-2 text-theme-sm text-ink">
            {freshSecret}
          </code>
          <Button type="button" size="small" variant="outlined" onClick={() => navigator.clipboard.writeText(freshSecret)}>
            Copy
          </Button>
        </div>
      )}

      <div className="space-y-3 rounded-lg border border-border p-4">
        <div className="flex items-start justify-between gap-4">
          <p className="min-w-0 break-words text-theme-xs font-medium text-ink-muted">
            We tell this address when an order is delivered, failed or refunded. Each message is signed in the{" "}
            <code>X-Hub-Signature-256</code> header.
          </p>
          {webhook && <StatusText severity={webhook.is_active ? "success" : "secondary"}>{webhook.is_active ? "Active" : "Paused"}</StatusText>}
        </div>
        <div>
          <Label htmlFor="webhook_url">Address (HTTPS)</Label>
          <Input
            id="webhook_url"
            value={url}
            onChange={(e) => setUrl(e.target.value)}
            placeholder="https://reseller-system.example/webhooks/pekangame"
          />
        </div>
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            size="small"
            disabled={busy || url.trim() === "" || url.trim() === (webhook?.url ?? "")}
            onClick={save}
          >
            {webhook ? "Update address" : "Save address"}
          </Button>
          {webhook && (
            <>
              <Button type="button" size="small" variant="outlined" disabled={busy} onClick={() =>
                ask({
                  title: "Make a new signing secret?",
                  body: "The current secret stops working at once. The reseller cannot check our messages until they put the new secret in their system.",
                  confirmLabel: "Make new secret",
                  danger: true,
                  onConfirm: rotate,
                })
              }>
                New secret
              </Button>
              <Button type="button" size="small" variant="outlined" disabled={busy} onClick={toggle}>
                {webhook.is_active ? "Pause" : "Resume"}
              </Button>
              <Button type="button" size="small" variant="outlined" severity="danger" disabled={busy} onClick={() =>
                ask({
                  title: "Remove this webhook?",
                  body: "The reseller's system no longer hears about its orders. Adding the address again makes a new secret. To stop it for a while, use Pause.",
                  confirmLabel: "Remove webhook",
                  danger: true,
                  onConfirm: remove,
                })
              }>
                Remove
              </Button>
            </>
          )}
        </div>
      </div>

      <CardTable
        className=""
        title={<h3 className="text-sm font-semibold text-ink">Messages sent</h3>}
        headers={["Event", "Order", "Status", "Tries", "Last answer", "When"]}
        rows={deliveries}
        empty="No messages sent yet."
        cells={(d) => [
          ["px-5 py-4 font-mono text-theme-xs text-ink", d.event],
          [`${TD} whitespace-nowrap`, d.order_number ?? "—"],
          [TD, <StatusText key="status" severity={DELIVERY_SEVERITY[d.status]}>{DELIVERY_LABEL[d.status]}</StatusText>],
          [TD, d.attempts],
          [TD, d.last_response_code ?? "—"],
          [`${TD} whitespace-nowrap`, formatDateTime(d.created_at)],
        ]}
      />

      {confirmDialog}
    </div>
  );
}

export default function ResellerWebhookModal({ isOpen, onClose, reseller }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title={<>Webhook: {reseller.business_name}</>} size="2xl">
      {isOpen && <Content key={reseller.id} reseller={reseller} />}
    </Modal>
  );
}
