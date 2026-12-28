"use client";

/**
 * ADR-075 PR-F decision 3, shared by ADR-125 decision 60: link and unlink a
 * bot-session WhatsApp group to its owner (a reseller or a manual supplier).
 * Onboarding: add the bot and the owner into one WhatsApp group, send any
 * message, and it shows up in the pending list within a few seconds, so the
 * admin picks it instead of pasting a raw group id. Every ownership rule
 * (one owner per group, one active group per supplier) is the backend's;
 * its refusal is shown as the error.
 */

import React, { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { CardTable, TD } from "@/components/tables/CardTable";
import { StatusText } from "@/components/orders/StatusText";
import { useConfirm } from "@/components/common/useConfirm";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { listPendingWhatsAppGroups, type WhatsAppGroup, type WhatsAppPendingLink } from "@/lib/whatsapp-groups";

interface Props {
  loadGroups: () => Promise<WhatsAppGroup[]>;
  link: (whatsappGroupId: string) => Promise<unknown>;
  setActive: (groupId: number, isActive: boolean) => Promise<unknown>;
  /** "reseller" or "supplier", used in the copy. */
  ownerNoun: string;
  onChanged?: () => void;
}

export default function WhatsAppGroupLinker({ loadGroups, link, setActive, ownerNoun, onChanged }: Props) {
  const [groups, setGroups] = useState<WhatsAppGroup[] | null>(null);
  const [pending, setPending] = useState<WhatsAppPendingLink[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [linking, setLinking] = useState<string | null>(null);
  const [togglingId, setTogglingId] = useState<number | null>(null);

  function refresh() {
    return Promise.all([loadGroups(), listPendingWhatsAppGroups()])
      .then(([g, p]) => {
        setGroups(g);
        setPending(p);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load WhatsApp groups."));
  }

  useEffect(() => {
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleLink(whatsappGroupId: string) {
    setError(null);
    setLinking(whatsappGroupId);
    try {
      await link(whatsappGroupId);
      await refresh();
      onChanged?.();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not link this group.");
    } finally {
      setLinking(null);
    }
  }

  async function handleToggle(group: WhatsAppGroup) {
    setError(null);
    setTogglingId(group.id);
    try {
      await setActive(group.id, !group.is_active);
      await refresh();
      onChanged?.();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not update this group.");
    } finally {
      setTogglingId(null);
    }
  }

  const { ask, confirmDialog } = useConfirm();
  const linkedGroupIds = new Set((groups ?? []).map((g) => g.whatsapp_group_id));
  const linkablePending = (pending ?? []).filter((p) => !linkedGroupIds.has(p.whatsapp_group_id));

  return (
    <div className="space-y-6">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <CardTable
        className=""
        title={<h3 className="text-sm font-semibold text-ink">Linked groups</h3>}
        headers={["Group ID", "Status", ""]}
        rows={groups ?? []}
        empty={groups === null ? "Loading…" : "No groups linked yet."}
        cells={(g) => [
          [
            "min-w-44 px-5 py-4 text-theme-xs text-ink",
            <>
              <span className="break-all font-mono">{g.whatsapp_group_id}</span>
              <span className="block text-ink-subtle">Linked {formatDateTime(g.created_at)}</span>
            </>,
          ],
          [TD, <StatusText key="status" severity={g.is_active ? "success" : "secondary"}>{g.is_active ? "Active" : "Unlinked"}</StatusText>],
          [
            "px-5 py-4 text-right",
            <Button
              key="toggle"
              type="button"
              size="small"
              variant="outlined"
              severity={g.is_active ? "danger" : undefined}
              disabled={togglingId === g.id}
              onClick={() =>
                g.is_active
                  ? ask({
                      title: "Unlink this WhatsApp group?",
                      body: `The bot stops answering this ${ownerNoun} in the group at once. You can link it again later.`,
                      confirmLabel: "Unlink",
                      danger: true,
                      onConfirm: () => handleToggle(g),
                    })
                  : handleToggle(g)
              }
            >
              {togglingId === g.id ? "…" : g.is_active ? "Unlink" : "Link again"}
            </Button>,
          ],
        ]}
      />

      <CardTable
        className=""
        title={
          <>
            <h3 className="text-sm font-semibold text-ink">Groups waiting to be linked</h3>
            <p className="mt-1 text-theme-xs text-ink-muted">
              Add the bot and this {ownerNoun} to one WhatsApp group, then send any message there. The group shows up here
              within a few seconds. Check the last message to be sure it is the right group.
            </p>
          </>
        }
        headers={["Group and last message", ""]}
        rows={linkablePending.map((p) => ({ ...p, id: p.whatsapp_group_id }))}
        empty={pending === null ? "Loading…" : "No groups waiting."}
        cells={(p) => [
          [
            "min-w-44 px-5 py-4 text-theme-xs text-ink",
            <>
              <span className="break-all font-mono">{p.whatsapp_group_id}</span>
              <span className="block break-words text-ink-subtle">
                {formatDateTime(p.last_message_at)}
                {p.last_message_preview && <> · &ldquo;{p.last_message_preview}&rdquo;</>}
              </span>
            </>,
          ],
          [
            "px-5 py-4 text-right",
            <Button key="link" type="button" size="small" className="whitespace-nowrap" disabled={linking === p.whatsapp_group_id} onClick={() => handleLink(p.whatsapp_group_id)}>
              {linking === p.whatsapp_group_id ? "…" : `Link to this ${ownerNoun}`}
            </Button>,
          ],
        ]}
      />

      {confirmDialog}
    </div>
  );
}
