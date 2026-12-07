"use client";

import { useEffect, useState } from "react";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogHeaderActions,
  DialogClose,
  DialogTitle,
  DialogContent,
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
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
import { ApiError } from "@/lib/api-client";
import { getBlacklistEntry, type BlacklistEntryDetail } from "@/lib/blacklist";

interface BlacklistHitsModalProps {
  entryId: number | null;
  onClose: () => void;
}

/**
 * FRAUD-3: "view history of orders blocked by a given entry." A
 * blocked attempt never creates an Order (FRAUD-2 rejects before
 * payment), so this renders blacklist_hits, not an orders list.
 */
function BlacklistHitsContent({ entryId }: { entryId: number }) {
  const [detail, setDetail] = useState<BlacklistEntryDetail | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    getBlacklistEntry(entryId)
      .then(setDetail)
      .catch((err: unknown) => {
        setError(err instanceof ApiError ? err.message : "Could not load blocked-attempt history.");
      });
  }, [entryId]);

  return (
    <>
      <p className="mb-5 text-sm text-ink-muted">
        Every checkout attempt{detail ? ` blocked by ${detail.value}` : " this entry blocked"} before payment or
        supplier submission.
      </p>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {error}
        </p>
      )}

      {detail === null && !error && (
        <p className="text-sm text-ink-muted">Loading…</p>
      )}

      {detail && detail.hits.length === 0 && (
        <p className="text-sm text-ink-muted">No blocked attempts recorded yet.</p>
      )}

      {detail && detail.hits.length > 0 && (
        <div className="overflow-hidden rounded-lg border border-border">
          <div className="max-w-full overflow-x-auto">
            <DataTable data={detail.hits} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-border">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className="px-4 py-2 text-start text-theme-xs font-medium text-ink-muted">Player ID</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-4 py-2 text-start text-theme-xs font-medium text-ink-muted">Email</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-4 py-2 text-start text-theme-xs font-medium text-ink-muted">Phone</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-4 py-2 text-start text-theme-xs font-medium text-ink-muted">IP</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-4 py-2 text-start text-theme-xs font-medium text-ink-muted">When</DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-border">
                    {({ item }) => {
                      const hit = item as unknown as (typeof detail.hits)[number];

                      return (
                        <DataTableRow key={hit.id}>
                          <DataTableCell className="px-4 py-3 text-theme-sm text-ink">{hit.player_id ?? "—"}</DataTableCell>
                          <DataTableCell className="px-4 py-3 text-theme-sm text-ink">{hit.customer_email ?? "—"}</DataTableCell>
                          <DataTableCell className="px-4 py-3 text-theme-sm text-ink">{hit.customer_phone ?? "—"}</DataTableCell>
                          <DataTableCell className="px-4 py-3 text-theme-sm text-ink">{hit.ip ?? "—"}</DataTableCell>
                          <DataTableCell className="px-4 py-3 text-theme-sm text-ink-muted">{new Date(hit.created_at).toLocaleString()}</DataTableCell>
                        </DataTableRow>
                      );
                    }}
                  </DataTableTBody>
                </DataTableTable>
              </DataTableTableContainer>
            </DataTable>
          </div>
        </div>
      )}
    </>
  );
}

export default function BlacklistHitsModal({ entryId, onClose }: BlacklistHitsModalProps) {
  return (
    <Dialog open={entryId !== null} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-2xl">
            <DialogHeader>
              <DialogTitle>Blocked Attempts</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {entryId !== null && <BlacklistHitsContent key={entryId} entryId={entryId} />}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
