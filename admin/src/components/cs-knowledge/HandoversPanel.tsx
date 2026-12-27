"use client";

/**
 * ADR-136 2026-12-26 addendum, decisions 8 and 9: the chats waiting for staff,
 * longest wait first, the ones staff hold, and the group that is told about
 * them. Staff take a chat by replying to the customer on the support number,
 * and give it back here or in the group (2026-12-27 addendum).
 */

import { useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";
import { SimpleSelect } from "@/components/ui/select";
import { notify } from "@/components/ui/toast";
import { StatusText } from "@/components/orders/StatusText";
import WhatsAppGroupLinker from "@/components/whatsapp/WhatsAppGroupLinker";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { giveBack, linkStaffGroup, listHandovers, listStaffGroups, reasonLabel, setStaffGroupActive, type Handover, type HandoverStatus } from "@/lib/cs-handovers";

function State({ handover }: { handover: Handover }) {
  if (handover.closed_by === "returned" || handover.returned_at) return <StatusText severity="info">Given back</StatusText>;
  if (handover.closed_by === "staff") return <StatusText severity="success">Staff replied</StatusText>;
  if (handover.closed_by === "not_attended") return <StatusText severity="danger">Not attended</StatusText>;
  return handover.reminded_at ? <StatusText severity="danger">Waiting, reminded</StatusText> : <StatusText severity="warn">Waiting</StatusText>;
}

const HINTS: Record<HandoverStatus, string> = {
  open: "Reply to the customer on the support number to take the chat.",
  with_staff: "The assistant is silent in these chats until the silence time in Settings passes, or you give them back.",
  closed: "Kept for 90 days.",
};
const EMPTY: Record<HandoverStatus, string> = {
  open: "No chat is waiting for staff.",
  with_staff: "Staff hold no chat. The assistant has them all.",
  closed: "No closed handovers yet.",
};

export default function HandoversPanel() {
  const [status, setStatus] = useState<HandoverStatus>("open");
  const [page, setPage] = useState(1);
  const [busyId, setBusyId] = useState<number | null>(null);
  const list = useListQuery(JSON.stringify({ status, page }), () => listHandovers(status, page));
  const error = listErrorMessage(list.error, "Could not load handovers.");
  const meta = list.data?.meta;

  async function returnChat(id: number) {
    setBusyId(id);
    try {
      await giveBack(id);
      notify.success("Given back. The assistant answers the customer's next message.");
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Could not give the chat back.");
    } finally {
      list.reload();
      setBusyId(null);
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-3">
        <div className="w-full sm:w-56">
          <SimpleSelect
            value={status}
            onChange={(v) => {
              setStatus(v as HandoverStatus);
              setPage(1);
            }}
            options={[
              { value: "open", label: "Waiting for staff" },
              { value: "with_staff", label: "With staff" },
              { value: "closed", label: "Closed" },
            ]}
          />
        </div>
        <Button size="small" variant="outlined" onClick={list.reload}>
          Refresh
        </Button>
        <p className="text-theme-xs text-ink-muted">{HINTS[status]}</p>
      </div>

      {error && <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}

      <div className="space-y-3">
        {(list.data?.data ?? []).map((h) => (
          <div key={h.id} className="rounded-lg border border-border bg-surface p-4">
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
              <p className="text-sm font-medium text-ink">
                #{h.id} · {reasonLabel(h.reason)}
              </p>
              {status === "with_staff" ? <StatusText severity="success">With staff</StatusText> : <State handover={h} />}
            </div>
            <p className="text-theme-sm whitespace-pre-line text-ink">{h.summary || "—"}</p>
            <p className="mt-2 text-theme-xs text-ink-muted">
              {h.customer_name ?? "No name"} · {h.phone_last4 ? `number ending ${h.phone_last4}` : "number hidden by WhatsApp"} · {h.brand ?? "Unknown brand"} ·{" "}
              {new Date(h.opened_at).toLocaleString()}
              {h.order_number && (
                <>
                  {" "}
                  ·{" "}
                  <Link href={`/admin/orders?search=${encodeURIComponent(h.order_number)}`} className="font-medium text-cyan-ink hover:underline">
                    {h.order_number}
                  </Link>
                </>
              )}
            </p>
            {status !== "closed" && (
              <div className="mt-3">
                <Button size="small" variant="outlined" disabled={busyId !== null} onClick={() => returnChat(h.id)}>
                  {busyId === h.id ? "Giving back…" : "Give back to the assistant"}
                </Button>
              </div>
            )}
          </div>
        ))}
        {list.data?.data.length === 0 && (
          <p className="rounded-lg border border-border bg-surface p-6 text-center text-sm text-ink-muted">
            {EMPTY[status]}
          </p>
        )}
        {!list.data && !error && <p className="p-6 text-center text-sm text-ink-muted">Loading…</p>}
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-ink-muted">
          <span>
            Page {meta.current_page} of {meta.last_page} ({meta.total} total)
          </span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={meta.current_page <= 1} onClick={() => setPage((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}

      <div className="rounded-lg border border-border bg-surface p-5">
        <h2 className="mb-1 text-sm font-semibold text-ink">CS Staff WhatsApp group</h2>
        <p className="mb-4 text-theme-xs text-ink-muted">One active group. Each handover and its reminder are posted there by the reseller bot number. Type .bantu in the group to see its commands.</p>
        <WhatsAppGroupLinker ownerNoun="support team" loadGroups={listStaffGroups} link={linkStaffGroup} setActive={setStaffGroupActive} />
      </div>
    </div>
  );
}
