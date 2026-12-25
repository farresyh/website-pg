"use client";

import { useState } from "react";
import Modal from "@/components/common/Modal";
import { Button } from "@/components/ui/button";
import type { GamePackage } from "@/lib/games";

/**
 * ADR-094 decision 13: the deactivate-cascade confirm — shown only
 * when the package being switched off is an active component of one
 * or more active combos (`active_combo_dependents`, already loaded
 * with the package list, no extra fetch). Mirrors AffiliateFormModal's
 * membership-disable warn-and-acknowledge pattern.
 */
export default function DeactivateCascadeDialog({
  pkg,
  onClose,
  onConfirm,
}: {
  pkg: GamePackage | null;
  onClose: () => void;
  onConfirm: () => Promise<void>;
}) {
  const [submitting, setSubmitting] = useState(false);

  async function handleConfirm() {
    setSubmitting(true);
    try {
      await onConfirm();
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Modal open={pkg !== null} onClose={onClose} title="Deactivate Package">
      {pkg && (
        <div className="space-y-4">
          <p className="text-sm text-ink">
            <span className="font-medium">{pkg.active_combo_dependents.length}</span> active combo(s) use{" "}
            <span className="font-medium">{pkg.name}</span> — deactivating it will deactivate them too:
          </p>
          <ul className="list-inside list-disc text-sm text-ink-muted">
            {pkg.active_combo_dependents.map((c) => (
              <li key={c.id}>{c.name}</li>
            ))}
          </ul>
          <div className="flex items-center justify-end gap-3 pt-2">
            <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
              Cancel
            </Button>
            <Button type="button" severity="danger" onClick={handleConfirm} disabled={submitting}>
              {submitting ? "Deactivating…" : "Deactivate Anyway"}
            </Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
