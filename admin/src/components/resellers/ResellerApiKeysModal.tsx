"use client";

/**
 * ADR-074 decision 1: admin issues/revokes a Reseller's Reseller API
 * credentials — the machine-facing counterpart to ResellerWalletModal's
 * money view. The plaintext key only ever exists in this component's
 * own state, right after issueResellerApiKey() returns — never stored,
 * never refetchable, gone the moment the modal closes or another key
 * is issued.
 */

import React, { useEffect, useState } from "react";
import Modal from "@/components/common/Modal";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import { StatusText } from "@/components/orders/StatusText";
import { useConfirm } from "@/components/common/useConfirm";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { notify } from "@/components/ui/toast";
import {
  listResellerApiKeys,
  issueResellerApiKey,
  revokeResellerApiKey,
  updateResellerApiKeyAllowedIps,
  type ResellerRow,
  type ResellerApiKey,
} from "@/lib/resellers";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  reseller: ResellerRow;
}

function Content({ reseller }: Omit<Props, "isOpen" | "onClose">) {
  const [keys, setKeys] = useState<ResellerApiKey[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [name, setName] = useState("");
  const [issuing, setIssuing] = useState(false);
  const { ask, confirmDialog } = useConfirm();
  const [freshPlainTextKey, setFreshPlainTextKey] = useState<string | null>(null);
  const [ipEditId, setIpEditId] = useState<number | null>(null);
  const [ipDraft, setIpDraft] = useState("");
  const [savingIps, setSavingIps] = useState(false);

  function refresh() {
    return listResellerApiKeys(reseller.id)
      .then(setKeys)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load API keys."));
  }

  useEffect(() => {
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reseller.id]);

  async function handleIssue(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setFreshPlainTextKey(null);

    setIssuing(true);
    try {
      const issued = await issueResellerApiKey(reseller.id, name);
      setFreshPlainTextKey(issued.plain_text_key);
      setName("");
      notify.success("API key issued");
      await refresh();
    } catch (err) {
      notify.error("Could not issue API key", err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setIssuing(false);
    }
  }

  function openIpEditor(key: ResellerApiKey) {
    setIpEditId(key.id);
    setIpDraft(key.allowed_ips.join("\n"));
    setError(null);
  }

  async function handleSaveIps(key: ResellerApiKey) {
    const ips = ipDraft
      .split(/[\s,]+/)
      .map((s) => s.trim())
      .filter(Boolean);

    setSavingIps(true);
    try {
      await updateResellerApiKeyAllowedIps(reseller.id, key.id, ips);
      notify.success("IP allowlist saved");
      setIpEditId(null);
      await refresh();
    } catch (err) {
      notify.error("Could not save the IP allowlist", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSavingIps(false);
    }
  }

  async function handleRevoke(key: ResellerApiKey) {
    try {
      await revokeResellerApiKey(reseller.id, key.id);
      notify.success("API key revoked");
      await refresh();
    } catch (err) {
      notify.error("Could not revoke key", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  const editing = keys?.find((k) => k.id === ipEditId);

  return (
    <div className="space-y-6">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      {freshPlainTextKey && (
        <div className="space-y-2 rounded-lg border border-warning-ink/30 bg-warning-surface p-4">
          <p className="text-theme-xs font-medium text-warning-ink">
            Copy this key now. It is shown only once.
          </p>
          <code className="block break-all rounded-md bg-surface px-3 py-2 text-theme-sm text-ink">
            {freshPlainTextKey}
          </code>
          <Button type="button" size="small" variant="outlined" onClick={() => navigator.clipboard.writeText(freshPlainTextKey)}>
            Copy
          </Button>
        </div>
      )}

      <form onSubmit={handleIssue} className="space-y-3 rounded-lg border border-border p-4">
        <p className="text-theme-xs font-medium text-ink-muted">
          Issue a key for the reseller&apos;s own system. It sends the key as a Bearer token with every API request.
        </p>
        <div className="flex flex-wrap items-end gap-3">
          <div className="min-w-48 flex-1">
            <Label htmlFor="api_key_name">Label</Label>
            <Input id="api_key_name" value={name} onChange={(e) => setName(e.target.value)} placeholder="Production key" required />
          </div>
          <Button type="submit" disabled={issuing}>
            {issuing ? "Issuing…" : "Issue key"}
          </Button>
        </div>
      </form>

      <CardTable
        className=""
        headers={["Label", "Last used", "Allowed IPs", "Status", ""]}
        rows={keys ?? []}
        empty={keys === null ? "Loading…" : "No API keys yet."}
        cells={(key) => [
          [TD_STRONG, <>{key.name}{key.is_test && <p className="text-theme-xs font-normal text-ink-muted">Test key</p>}</>],
          [
            `${TD} whitespace-nowrap`,
            <>
              {key.last_used_at ? formatDateTime(key.last_used_at) : "Never"}
              {key.last_used_ip && <span className="block text-theme-xs text-ink-subtle">from {key.last_used_ip}</span>}
            </>,
          ],
          [
            `${TD} whitespace-nowrap`,
            key.revoked_at ? (
              "—"
            ) : (
              <Button type="button" size="small" variant="outlined" onClick={() => openIpEditor(key)}>
                {key.allowed_ips.length === 0 ? "Any IP" : `${key.allowed_ips.length} IP${key.allowed_ips.length > 1 ? "s" : ""}`} · Edit
              </Button>
            ),
          ],
          [
            `${TD} whitespace-nowrap`,
            key.revoked_at ? (
              <>
                <StatusText severity="danger">Revoked</StatusText>
                <span className="block text-theme-xs text-ink-subtle">{formatDateTime(key.revoked_at)}</span>
              </>
            ) : (
              <StatusText severity="success">Active</StatusText>
            ),
          ],
          [
            "px-5 py-4 text-right",
            !key.revoked_at && (
              <Button
                type="button"
                size="small"
                variant="outlined"
                severity="danger"
                onClick={() =>
                  ask({
                    title: `Revoke ${key.name}?`,
                    body: "The reseller's system stops working with this key at once. This cannot be undone; they need a new key to order through the API again.",
                    confirmLabel: "Revoke key",
                    danger: true,
                    onConfirm: () => handleRevoke(key),
                  })
                }
              >
                Revoke
              </Button>
            ),
          ],
        ]}
      />

      {editing && !editing.revoked_at && (
        <div className="space-y-3 rounded-lg border border-border bg-subtle p-4">
          <div>
            <Label htmlFor="api_key_ips">Allowed IPs for {editing.name}</Label>
            <Textarea
              id="api_key_ips"
              value={ipDraft}
              onChange={(e) => setIpDraft(e.target.value)}
              rows={4}
              placeholder={"203.0.113.7\n198.51.100.24"}
              className="font-mono text-theme-xs"
            />
            <p className="mt-1 text-theme-xs text-ink-muted">One address per line, no ranges. Leave empty to allow any IP.</p>
          </div>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="outlined" onClick={() => setIpEditId(null)}>
              Cancel
            </Button>
            <Button type="button" disabled={savingIps} onClick={() => handleSaveIps(editing)}>
              {savingIps ? "Saving…" : "Save IPs"}
            </Button>
          </div>
        </div>
      )}

      {confirmDialog}
    </div>
  );
}

export default function ResellerApiKeysModal({ isOpen, onClose, reseller }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title={<>API keys: {reseller.business_name}</>} size="2xl">
      {isOpen && <Content key={reseller.id} reseller={reseller} />}
    </Modal>
  );
}
