"use client";

/**
 * ADR-147 decision 20: "Off at supplier", which replaced Pending
 * Reactivation. Every package off for a supplier reason, with why, since
 * when, and what the supplier says about its product (status and cutoff).
 * A package goes back on sale by itself once its supplier path clears
 * (decision 15), so there is no Approve; Dismiss is the admin's "never
 * sell this on its own again" (restorable from Manually Dismissed Packages).
 * A product we switched off in our own supplier panel (ADR-147 2026-12-18
 * addendum) is listed apart, folded: it comes back when switched on there.
 */

import { useEffect, useState } from "react";
import { useListQuery } from "@/hooks/useListQuery";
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
import { ApiError } from "@/lib/api-client";
import { type OffAtSupplierPackage, bulkDismissOffAtSupplier, dismissOffAtSupplier, listOffAtSupplier } from "@/lib/price-sync";

function since(iso: string | null): string {
  if (!iso) return "—";
  const minutes = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 60_000));
  if (minutes < 60) return `${minutes} min`;
  if (minutes < 60 * 48) return `${Math.floor(minutes / 60)} h`;
  return `${Math.floor(minutes / 1440)} days`;
}

const HEAD = "px-5 py-3 text-start text-theme-xs font-medium text-ink-muted";

export default function OffAtSupplierSection({
  refreshKey,
  onChanged,
  onError,
}: {
  /** Bumped by the page's Refresh to reload the list. */
  refreshKey: number;
  /** After a dismiss: the stat card and Manually Dismissed Packages move. */
  onChanged: () => void;
  onError: (message: string) => void;
}) {
  const list = useListQuery(String(refreshKey), listOffAtSupplier);
  const items = list.data;
  const [picked, setPicked] = useState<Set<number>>(new Set());
  // Only rows still listed can be acted on after a reload.
  const selected = new Set((items ?? []).filter((p) => picked.has(p.id)).map((p) => p.id));
  const [busy, setBusy] = useState(false);
  const atSupplier = (items ?? []).filter((p) => !p.off_in_panel);
  const inPanel = (items ?? []).filter((p) => p.off_in_panel);

  useEffect(() => {
    if (list.error) onError(list.error instanceof ApiError ? list.error.message : "Could not load packages off at supplier.");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [list.error]);

  async function dismiss(ids: number[]) {
    if (busy || ids.length === 0) return;
    setBusy(true);
    try {
      if (ids.length === 1) {
        await dismissOffAtSupplier(ids[0]);
      } else {
        await bulkDismissOffAtSupplier(ids);
      }
      list.mutate((prev) => prev.filter((p) => !ids.includes(p.id)));
      setPicked(new Set());
      onChanged();
    } catch (err) {
      onError(err instanceof ApiError ? err.message : "Could not dismiss.");
    } finally {
      setBusy(false);
    }
  }

  function toggle(id: number) {
    setPicked((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  }

  function table(rows: OffAtSupplierPackage[], empty: string) {
    return (
      <div className="mb-8 overflow-hidden rounded-lg border border-border bg-surface">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={rows} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="w-10 px-5 py-3">{null}</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Package</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Game</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Reason</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Off for</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>At supplier</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Cutoff</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const p = item as unknown as OffAtSupplierPackage;

                    return (
                      <DataTableRow key={p.id}>
                        <DataTableCell className="px-5 py-4">
                          <input type="checkbox" aria-label={`Select ${p.name}`} checked={selected.has(p.id)} onChange={() => toggle(p.id)} />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <span className="font-medium text-ink">{p.name}</span>
                          <br />
                          <span className="text-theme-xs text-ink-subtle">
                            {p.supplier_package_ref ?? "—"} · {p.supplier?.name ?? "—"}
                          </span>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{p.game?.name ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink">{p.reason_label}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{since(p.deactivated_at)}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {p.supplier_status ?? "not listed"}
                          {p.supplier_status_since && <span className="text-theme-xs text-ink-subtle"> · {since(p.supplier_status_since)}</span>}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{p.cutoff ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Button size="small" variant="outlined" disabled={busy} onClick={() => dismiss([p.id])}>
                            Dismiss
                          </Button>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {items && rows.length === 0 && empty && <p className="p-6 text-center text-sm text-ink-muted">{empty}</p>}
        </div>
      </div>
    );
  }

  return (
    <>
      <div className="mb-3 flex items-center justify-between">
        <div>
          <h2 className="text-section-title font-semibold text-ink">Off at Supplier</h2>
          <p className="text-theme-xs text-ink-subtle">Goes back on sale by itself when the supplier lists it again. Dismiss keeps it off for good.</p>
        </div>
        {selected.size > 0 && (
          <Button size="small" variant="outlined" disabled={busy} onClick={() => dismiss(Array.from(selected))}>
            Dismiss Selected ({selected.size})
          </Button>
        )}
      </div>

      {table(atSupplier, "No package is off at its supplier.")}

      {inPanel.length > 0 && (
        <details className="mb-8">
          <summary className="mb-3 cursor-pointer text-theme-sm font-medium text-ink">
            Switched off in your supplier panel ({inPanel.length})
            <span className="ml-2 text-theme-xs font-normal text-ink-subtle">Goes back on sale by itself when you switch it on in the panel.</span>
          </summary>
          {table(inPanel, "")}
        </details>
      )}
    </>
  );
}
