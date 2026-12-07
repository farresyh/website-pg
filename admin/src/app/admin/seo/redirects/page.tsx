"use client";

/** ADR-029 decision 3/9, addendum 2 decision 15: affiliate-scoped exact-path redirects, hit-counted. */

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
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { listRedirects, createRedirect, updateRedirect, deleteRedirect, type Redirect } from "@/lib/seo";
import SaveRedirectModal from "@/components/seo/SaveRedirectModal";

export default function RedirectsPage() {
  const router = useRouter();
  const session = useClientSession();
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<Redirect | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const list = useListQuery(session ? "redirects" : null, listRedirects);
  const redirects = list.data;
  const listError = listErrorMessage(list.error, "Could not load redirects.");
  const refresh = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleSubmit(values: Parameters<typeof createRedirect>[0]) {
    if (!session) return;
    if (editing) {
      await updateRedirect(editing.id, values);
      notify.success("Redirect updated");
    } else {
      await createRedirect(values);
      notify.success("Redirect created");
    }
    setModalOpen(false);
    setEditing(null);
    refresh();
  }

  async function handleDelete(redirect: Redirect) {
    if (!session) return;
    setDeletingId(redirect.id);
    try {
      await deleteRedirect(redirect.id);
      notify.success("Redirect deleted");
      refresh();
    } catch (err) {
      notify.error("Could not delete redirect", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Redirects</h1>
          <p className="mt-1 text-sm text-ink-muted">Exact-path 301/302 redirects, tracked by hit count.</p>
        </div>
        <Button size="small" onClick={() => { setEditing(null); setModalOpen(true); }}>
          <PlusIcon />
          Add Redirect
        </Button>
      </div>

      {listError && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{listError}</p>
      )}

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={redirects ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">From</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">To</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Hits</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const r = item as unknown as Redirect;

                    return (
                      <DataTableRow key={r.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{r.from_path}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{r.to_path}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{r.status_code}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{r.hit_count}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex gap-3">
                            <button type="button" className="text-cyan-ink hover:underline" onClick={() => { setEditing(r); setModalOpen(true); }}>Edit</button>
                            <button type="button" className="text-danger-ink hover:underline" disabled={deletingId === r.id} onClick={() => handleDelete(r)}>Delete</button>
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {redirects?.length === 0 && <p className="p-6 text-center text-sm text-ink-muted">No redirects yet.</p>}
        </div>
      </div>

      <SaveRedirectModal
        isOpen={modalOpen}
        redirect={editing}
        onClose={() => { setModalOpen(false); setEditing(null); }}
        onSubmit={handleSubmit}
      />
    </div>
  );
}
