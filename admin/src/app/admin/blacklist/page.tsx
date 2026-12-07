"use client";

/**
 * ADR-007 / FRAUD-1..3. Independent of any supplier-side blacklist —
 * checked at checkout (CheckoutController::assertNotBlacklisted())
 * before payment or supplier submission (prd.md §7.1 step 5).
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type BlacklistEntry,
  listBlacklistEntries,
  createBlacklistEntry,
  deactivateBlacklistEntry,
} from "@/lib/blacklist";
import CreateBlacklistEntryModal from "@/components/blacklist/CreateBlacklistEntryModal";
import BlacklistHitsModal from "@/components/blacklist/BlacklistHitsModal";

const TYPE_LABEL: Record<BlacklistEntry["type"], string> = {
  player_id: "Player ID",
  email: "Email",
  phone: "Phone",
};

export default function BlacklistPage() {
  const router = useRouter();
  const session = useClientSession();

  const [isModalOpen, setIsModalOpen] = useState(false);
  const [deactivatingId, setDeactivatingId] = useState<number | null>(null);
  const [historyEntryId, setHistoryEntryId] = useState<number | null>(null);

  const list = useListQuery(session ? "blacklist" : null, listBlacklistEntries);
  const data = list.data;
  const error = listErrorMessage(list.error, "Could not load blacklist entries.");
  const refresh = list.reload;

  useEffect(() => {
    // A plain function call, not the useClientSession() hook above: this
    // effect needs an immediate, authoritative read the moment it runs
    // (real browser storage, no SSR/hydration snapshot involved),
    // not the hook's hydration-safe-but-eventually-consistent value —
    // using the hook here raced its own resync on a hard navigation and
    // fired a false redirect while a valid session existed, caught live.
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleCreate(values: Parameters<typeof createBlacklistEntry>[0]) {
    if (!session) return;
    await createBlacklistEntry(values);
    notify.success("Blacklist entry added");
    setIsModalOpen(false);
    refresh();
  }

  async function handleDeactivate(entry: BlacklistEntry) {
    if (!session) return;
    setDeactivatingId(entry.id);

    try {
      await deactivateBlacklistEntry(entry.id);
      notify.success("Entry deactivated");
      refresh();
    } catch (err) {
      notify.error("Could not deactivate entry", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setDeactivatingId(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Blacklist</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Internal fraud blacklist — blocks checkout independent of any supplier-side blacklist.
          </p>
        </div>
        <Button size="small" className="shrink-0 whitespace-nowrap" onClick={() => setIsModalOpen(true)}>
          <PlusIcon />
          Add Entry
        </Button>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div className="rounded-lg border border-border bg-surface shadow-xs p-4">
          <p className="text-theme-xs text-ink-muted">Active</p>
          <p className="mt-1 text-lg font-semibold text-ink">{data?.stats.active ?? 0}</p>
        </div>
        <div className="rounded-lg border border-border bg-surface shadow-xs p-4">
          <p className="text-theme-xs text-ink-muted">Total</p>
          <p className="mt-1 text-lg font-semibold text-ink">{data?.stats.total ?? 0}</p>
        </div>
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={data?.entries ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Type</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Value</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Reason</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Added By</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Blocked Attempts</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const entry = item as unknown as BlacklistEntry;

                    return (
                      <DataTableRow key={entry.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{TYPE_LABEL[entry.type]}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{entry.value}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{entry.reason}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{entry.creator?.name ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <button
                            type="button"
                            onClick={() => setHistoryEntryId(entry.id)}
                            className="text-cyan-ink hover:underline"
                          >
                            {entry.hits_count ?? 0}
                          </button>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={entry.is_active ? "success" : "secondary"}>
                            {entry.is_active ? "Active" : "Inactive"}
                          </Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          {entry.is_active ? (
                            <Button
                              size="small"
                              severity="danger"
                              disabled={deactivatingId === entry.id}
                              onClick={() => handleDeactivate(entry)}
                            >
                              Remove
                            </Button>
                          ) : (
                            <span className="text-ink-subtle">—</span>
                          )}
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {data?.entries.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No blacklist entries yet.</p>
          )}
        </div>
      </div>

      <CreateBlacklistEntryModal isOpen={isModalOpen} onClose={() => setIsModalOpen(false)} onSubmit={handleCreate} />
      {session && (
        <BlacklistHitsModal entryId={historyEntryId} onClose={() => setHistoryEntryId(null)} />
      )}
    </div>
  );
}
