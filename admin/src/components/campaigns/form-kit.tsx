"use client";

/** What the KOL campaign and event promo dialogs share: the dialog, submit and error handling, and a package list. */

import React, { useState } from "react";
import Modal from "@/components/common/Modal";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { rm, type RejectedPackage } from "@/lib/campaigns";

export function FormDialog({ open, title, onClose, children }: { open: boolean; title: string; onClose: () => void; children: React.ReactNode }) {
  return (
    <Modal open={open} onClose={onClose} title={title} size="lg">
      {open && children}
    </Modal>
  );
}

/** Submit + error handling shared by the forms; a 422 shows its first field message. */
export function useSubmit(onClose: () => void) {
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function run(fn: () => Promise<unknown>) {
    setError(null);
    setBusy(true);
    try {
      await fn();
      onClose();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setBusy(false);
    }
  }

  return { error, busy, run };
}

export function Actions({ busy, onClose, label }: { busy: boolean; onClose: () => void; label: string }) {
  return (
    <div className="flex items-center justify-end gap-3 pt-2">
      <Button type="button" variant="outlined" onClick={onClose} disabled={busy}>
        Cancel
      </Button>
      <Button type="submit" disabled={busy}>
        {busy ? "Saving…" : label}
      </Button>
    </div>
  );
}

export function ErrorLine({ error }: { error: string | null }) {
  return error ? <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p> : null;
}

/** The packages a discount is refused on, or loses money on, by name and price. */
export function PackageList<T extends RejectedPackage>({ rows, detail }: { rows: T[]; detail?: (row: T) => string }) {
  return (
    <ul className="mt-1 max-h-32 space-y-0.5 overflow-y-auto text-ink-muted">
      {rows.map((p) => (
        <li key={p.package_id}>
          {p.game_name} · {p.package_name} ({rm(p.price_sen)}){detail ? `: ${detail(p)}` : ""}
        </li>
      ))}
    </ul>
  );
}
