"use client";

/**
 * ADR-136 2026-12-26 addendum, decisions 8 and 9: the chats waiting for staff,
 * longest wait first, and the group that is told about them. Read only: staff
 * take a chat by replying to the customer on the support number.
 */

import { useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";
import { SimpleSelect } from "@/components/ui/select";
import { StatusText } from "@/components/orders/StatusText";
import WhatsAppGroupLinker from "@/components/whatsapp/WhatsAppGroupLinker";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { linkStaffGroup, listHandovers, listStaffGroups, reasonLabel, setStaffGroupActive, type Handover, type HandoverStatus } from "@/lib/cs-handovers";

function State({ handover }: { handover: Handover }) {
  if (handover.closed_by === "staff") return <StatusText severity="success">Staff replied</StatusText>;
  if (handover.closed_by === "not_attended") return <StatusText severity="danger">Not attended</StatusText>;
  return handover.reminded_at ? <StatusText severity="danger">Waiting, reminded</StatusText> : <StatusText severity="warn">Waiting</StatusText>;
}

export default function HandoversPanel() {
  const [status, setStatus] = useState<HandoverStatus>("open");
  const [page, setPage] = useState(1);
  const list = useListQuery(JSON.stringify({ status, page }), () => listHandovers(status, page));
  const error = listErrorMessage(list.error, "Could not load handovers.");
  const meta = list.data?.meta;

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
              { value: "closed", label: "Closed" },
            ]}
          />
        </div>
        <Button size="small" variant="outlined" onClick={list.reload}>
          Refresh
        </Button>
        <p className="text-theme-xs text-ink-muted">Reply to the customer on the support number and the chat closes here by itself.</p>
      </div>

      {error && <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}

      <div className="space-y-3">
        {(list.data?.data ?? []).map((h) => (
          <div key={h.id} className="rounded-lg border border-border bg-surface p-4">
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
              <p className="text-sm font-medium text-ink">{reasonLabel(h.reason)}</p>
              <State handover={h} />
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
          </div>
        ))}
        {list.data?.data.length === 0 && (
          <p className="rounded-lg border border-border bg-surface p-6 text-center text-sm text-ink-muted">
            {status === "open" ? "No chat is waiting for staff." : "No closed handovers yet."}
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
        <p className="mb-4 text-theme-xs text-ink-muted">One active group. Each handover and its reminder are posted there by the reseller bot number.</p>
        <WhatsAppGroupLinker ownerNoun="support team" loadGroups={listStaffGroups} link={linkStaffGroup} setActive={setStaffGroupActive} />
      </div>
    </div>
  );
}
