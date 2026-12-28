"use client";

/** The wallet tiers under the Resellers list (ADR-073 decision 1): the table, its form and its delete. */

import { useState } from "react";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import ConfirmModal from "@/components/common/ConfirmModal";
import ResellerTierFormModal from "@/components/resellers/ResellerTierFormModal";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { createResellerTier, deleteResellerTier, updateResellerTier, type ResellerTier } from "@/lib/resellers";

interface Props {
  tiers: ResellerTier[];
  busy: number | null;
  /** The page's own runner: one busy row at a time, and a toast for the result. */
  guard: (key: number, fn: () => Promise<void>, success?: string) => Promise<void>;
  onChanged: () => Promise<void>;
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
            <h2 className="text-base font-semibold text-ink">Wallet tiers</h2>
            <p className="text-theme-xs text-ink-muted">
              Fee-less prepaid-wallet tiers (ADR-073). Markup % is applied over supplier cost price on every wallet
              order. A tier&apos;s markup is fixed once it exists, and moving a reseller to another tier takes effect
              on the 1st (ADR-139).
            </p>
          </div>
          <Button size="small" onClick={() => { setEditingTier(null); setTierFormOpen(true); }}>
            <PlusIcon />
            Add Tier
          </Button>
        </div>

        <CardTable
          className="shadow-xs"
          headers={["Name", "Markup %", "Resellers", "Active", "Price List", "Actions"]}
          rows={tiers}
          empty="No tiers yet."
          cells={(t) => [
            [TD_STRONG, t.name],
            [TD, <>{t.markup_percent}%</>],
            [TD, t.resellers_count],
            ["px-5 py-4", <Tag key="active" severity={t.is_active ? "success" : "secondary"}>{t.is_active ? "yes" : "no"}</Tag>],
            ["px-5 py-4", <Tag key="price-list" severity={t.show_on_price_list ? "success" : "secondary"}>{t.show_on_price_list ? "shown" : "hidden"}</Tag>],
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
          Soft-delete. Blocked if any reseller is currently assigned to this tier.
        </p>
      </ConfirmModal>
    </>
  );
}
