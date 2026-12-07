"use client";

/**
 * GAME-6 — dedicated drag-drop reorder mode for /admin/games. Operates
 * on the full, unfiltered game list (not whatever search/status filter
 * the main list currently has) so the submitted order always covers
 * every game — a partial reorder would leave `sort_order` mismatched
 * against games left out of the drag list. Local-only until "Save
 * Order" is pressed (mirrors the reference the founder supplied);
 * "Cancel" discards the local order with no write at all.
 */

import { useState } from "react";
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
  DataTableRowReorder,
} from "@/components/ui/datatable";
import { Button } from "@/components/ui/button";
import type { Game } from "@/lib/games";

function GripIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" className="text-ink-subtle">
      <circle cx="5" cy="3" r="1.3" fill="currentColor" />
      <circle cx="11" cy="3" r="1.3" fill="currentColor" />
      <circle cx="5" cy="8" r="1.3" fill="currentColor" />
      <circle cx="11" cy="8" r="1.3" fill="currentColor" />
      <circle cx="5" cy="13" r="1.3" fill="currentColor" />
      <circle cx="11" cy="13" r="1.3" fill="currentColor" />
    </svg>
  );
}

export default function ReorderGamesView({
  initialGames,
  onSave,
  onCancel,
}: {
  initialGames: Game[];
  onSave: (orderedIds: number[]) => Promise<void>;
  onCancel: () => void;
}) {
  const [order, setOrder] = useState<Game[]>(initialGames);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function handleSave() {
    setSaving(true);
    setError(null);
    try {
      await onSave(order.map((g) => g.id));
    } catch {
      setError("Could not save the new order.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div>
      <div className="mb-4 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Reorder Games</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Drag games to reorder. This is also the order Quick Top-Up picks its tiles from.
          </p>
        </div>
        <div className="flex gap-2">
          <Button size="small" variant="outlined" onClick={onCancel} disabled={saving}>
            Cancel
          </Button>
          <Button size="small" severity="success" onClick={handleSave} disabled={saving}>
            {saving ? "Saving…" : "Save Order"}
          </Button>
        </div>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="mb-4 rounded-lg bg-info-surface px-4 py-3 text-sm text-cyan-ink">
        Drag the grip handle to reorder. Click &quot;Save Order&quot; when done — nothing is saved until then.
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable
            data={order}
            dataKey="id"
            reorderableRows
            onRowReorder={(event) => setOrder(event.value as unknown as Game[])}
          >
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="w-10 px-3 py-3" />
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Name</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Category</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item, index }) => {
                    const game = item as unknown as Game;

                    return (
                      <DataTableRow key={game.id}>
                        <DataTableCell className="px-3 py-4">
                          <DataTableRowReorder rowIndex={index} className="cursor-grab active:cursor-grabbing">
                            <GripIcon />
                          </DataTableRowReorder>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{game.name}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{game.category ?? "—"}</DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {order.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No games to reorder.</p>
          )}
        </div>
      </div>
    </div>
  );
}
