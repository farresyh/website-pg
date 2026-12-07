"use client";

/** ADR-120 decision 13: the platform FAQ — homepage + order-status text and the homepage `FAQPage` JSON-LD, for every brand. */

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
import { listFaqs, createFaq, updateFaq, deleteFaq, type Faq } from "@/lib/seo";
import SaveFaqModal from "@/components/seo/SaveFaqModal";

export default function FaqPage() {
  const router = useRouter();
  const session = useClientSession();
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<Faq | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const list = useListQuery(session ? "faqs" : null, listFaqs);
  const faqs = list.data;
  const listError = listErrorMessage(list.error, "Could not load the FAQ.");
  const refresh = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleSubmit(values: Parameters<typeof createFaq>[0]) {
    if (!session) return;
    if (editing) {
      await updateFaq(editing.id, values);
      notify.success("FAQ updated");
    } else {
      await createFaq(values);
      notify.success("FAQ created");
    }
    setModalOpen(false);
    setEditing(null);
    refresh();
  }

  async function handleDelete(faq: Faq) {
    if (!session) return;
    setDeletingId(faq.id);
    try {
      await deleteFaq(faq.id);
      notify.success("FAQ deleted");
      refresh();
    } catch (err) {
      notify.error("Could not delete the question", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">FAQ</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Shown on the homepage and order status page of every brand, and read by search engines and AI assistants. Use <code>{"{store_name}"}</code> for the store name.
          </p>
        </div>
        <Button size="small" onClick={() => { setEditing(null); setModalOpen(true); }}>
          <PlusIcon />
          Add Question
        </Button>
      </div>

      {listError && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{listError}</p>
      )}

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={faqs ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">#</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Question</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const f = item as unknown as Faq;

                    return (
                      <DataTableRow key={f.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{f.sort_order}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink">
                          <p className="font-medium">{f.question}</p>
                          <p className="mt-1 line-clamp-2 text-ink-muted">{f.answer}</p>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{f.is_active ? "Shown" : "Hidden"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex gap-3">
                            <button type="button" className="text-cyan-ink hover:underline" onClick={() => { setEditing(f); setModalOpen(true); }}>Edit</button>
                            <button type="button" className="text-danger-ink hover:underline" disabled={deletingId === f.id} onClick={() => handleDelete(f)}>Delete</button>
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {faqs?.length === 0 && <p className="p-6 text-center text-sm text-ink-muted">No questions yet — the FAQ section is hidden on the storefront.</p>}
        </div>
      </div>

      <SaveFaqModal
        isOpen={modalOpen}
        faq={editing}
        nextSortOrder={(faqs ?? []).reduce((max, f) => Math.max(max, f.sort_order), 0) + 1}
        onClose={() => { setModalOpen(false); setEditing(null); }}
        onSubmit={handleSubmit}
      />
    </div>
  );
}
