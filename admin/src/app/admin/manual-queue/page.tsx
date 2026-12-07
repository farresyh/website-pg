"use client";

/**
 * ADR-125 decisions 8/16: every paid order on a manual supplier still
 * waiting for a human (Pending, or NeedsReview after a worker died),
 * oldest first. The supplier is told in its WhatsApp group and usually
 * closes the order there (`.done` / `.gagal`, ADR-125 PR 2); this is the
 * fallback. Stale means past the supplier's reply SLA. Any admin may confirm (Q10).
 */

import React, { useEffect, useState } from "react";
import Link from "next/link";
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { useClientSession } from "@/hooks/useClientSession";
import { type ManualQueueItem, listManualQueue } from "@/lib/orders";
import ManualOrderActions from "@/components/orders/ManualOrderActions";

const rm = (sen: number) => `RM ${(sen / 100).toFixed(2)}`;

export default function ManualQueuePage() {
  const session = useClientSession();
  const [items, setItems] = useState<ManualQueueItem[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  function load() {
    return listManualQueue()
      .then((list) => {
        setItems(list);
        setError(null);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the queue."));
  }

  function refresh() {
    void load();
  }

  useEffect(() => {
    if (session) void load();
  }, [session]);

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Manual Queue</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Login top-ups waiting for the supplier. The supplier usually closes them in its WhatsApp group; confirm here
            only if it tells you another way.
          </p>
        </div>
        <Button size="small" variant="outlined" onClick={refresh}>Refresh</Button>
      </div>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {items === null && !error && <p className="text-sm text-ink-muted">Loading…</p>}
      {items?.length === 0 && (
        <p className="rounded-lg border border-border bg-surface shadow-xs p-6 text-center text-sm text-ink-muted">
          Nothing waiting.
        </p>
      )}

      <ul className="space-y-3">
        {items?.map((item) => (
          <li key={item.id} className="rounded-lg border border-border bg-surface shadow-xs p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="space-y-1 text-sm">
                <p className="font-medium text-ink">
                  <Link href={`/admin/orders?order=${item.id}`} className="hover:underline">{item.order_number}</Link>{" "}
                  {item.delivery_status === "needs_review" && <Tag severity="warn">Needs review</Tag>}{" "}
                  {item.is_stale && <Tag severity="danger">Stale</Tag>}{" "}
                  {item.login_wiped && <Tag severity="danger">Login wiped</Tag>}
                </p>
                <p className="text-ink-muted">
                  {item.package ?? "—"} · {item.game ?? "—"} · {item.supplier ?? "—"}
                </p>
                <p className="text-ink-muted">
                  Login: <span className="font-mono">{item.player_id}</span> · Cost {rm(item.cost_price)} · Sold {rm(item.selling_price)}
                </p>
                <p className="text-theme-xs text-ink-subtle">Paid {item.paid_at ? new Date(item.paid_at).toLocaleString() : "—"}</p>
              </div>
              <ManualOrderActions order={item} onDone={refresh} />
            </div>
          </li>
        ))}
      </ul>
    </div>
  );
}
