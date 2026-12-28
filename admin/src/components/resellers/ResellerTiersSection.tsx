"use client";

/** The wallet tiers under the Resellers list (ADR-073 decision 1): the table, its form and its delete. */

import { useState } from "react";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import ConfirmModal from "@/components/common/ConfirmModal";
import ResellerTierFormModal from "@/components/resellers/ResellerTierFormModal";
import { Button } from "@/components/ui/button";
import { StatusText } from "@/components/orders/StatusText";
import { notify } from "@/components/ui/toast";
import { createResellerTier, deleteResellerTier, updateResellerTier, type ResellerTier } from "@/lib/resellers";

interface Props {
  tiers: ResellerTier[];
  busy: number | null;
  /** The page's own runner: one busy row at a time, and a toast for the result. */
  guard: (key: number, fn: () => Promise<void>, success?: string) => Promise<void>;
  onChanged: () => Promise<unknown>;
}

export default function ResellerTiersSection({ tiers, busy, guard, onChanged }: Props) {
  const [tierFormOpen, setTierFormOpen] = useState(false);
  const [editingTier, setEditingTier] = useState<ResellerTier | null>(null);
  const [deleteTierTarget, setDeleteTierTarget] = useState<ResellerTier | null>(null);

  return (
    <>
      <div className="mt-10">
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-section-title font-semibold text-ink">Wallet tiers</h2>
            <p className="mt-1 max-w-3xl text-theme-xs text-ink-muted">
              The price level of each reseller. Markup % is added to our cost on every order, and there is no monthly
              fee. A tier&apos;s markup cannot change after you create it. Moving a reseller to another tier starts on
              the 1st of the next month.
            </p>
          </div>
          <Button size="small" onClick={() => { setEditingTier(null); setTierFormOpen(true); }}>
            <PlusIcon />
            Add tier
          </Button>
        </div>

        <CardTable
          className=""
          headers={["Name", "Markup %", "Resellers", "Active", "Price list", "Actions"]}
          rows={tiers}
          empty="No tiers yet."
          cells={(t) => [
            [TD_STRONG, t.name],
            [TD, <>{t.markup_percent}%</>],
            [TD, t.resellers_count],
            ["px-5 py-4", <StatusText key="active" severity={t.is_active ? "success" : "secondary"}>{t.is_active ? "Yes" : "No"}</StatusText>],
            ["px-5 py-4", <StatusText key="price-list" severity={t.show_on_price_list ? "success" : "secondary"}>{t.show_on_price_list ? "Shown" : "Hidden"}</StatusText>],
            [
              "px-5 py-4",
              <div key="actions" className="flex gap-1.5">
                <Button size="small" variant="outlined" onClick={() => { setEditingTier(t); setTierFormOpen(true); }}>
                  Edit
                </Button>
                <Button size="small" variant="outlined" severity="danger" onClick={() => setDeleteTierTarget(t)}>
                  Delete
                </Button>
              </div>,
            ],
          ]}
        />
      </div>

      <ResellerTierFormModal
        isOpen={tierFormOpen}
        onClose={() => { setTierFormOpen(false); setEditingTier(null); }}
        editing={editingTier}
        onSubmit={async (values) => {
          if (editingTier) {
            await updateResellerTier(editingTier.id, values);
            notify.success("Tier updated");
          } else {
            await createResellerTier(values);
            notify.success("Tier created");
          }
          setTierFormOpen(false);
          setEditingTier(null);
          await onChanged();
        }}
      />

      {/* Delete tier confirm */}
      <ConfirmModal
        open={deleteTierTarget !== null}
        onClose={() => setDeleteTierTarget(null)}
        title={<>Delete tier {deleteTierTarget?.name}?</>}
        confirmLabel="Delete"
        danger
        disabled={busy === deleteTierTarget?.id}
        onConfirm={() =>
          deleteTierTarget &&
          guard(deleteTierTarget.id, async () => {
            await deleteResellerTier(deleteTierTarget.id);
            setDeleteTierTarget(null);
            await onChanged();
          })
        }
      >
        <p className="text-sm text-ink-muted">
          The tier is no longer offered. A tier that still has resellers cannot be deleted; move them first.
        </p>
      </ConfirmModal>
    </>
  );
}
