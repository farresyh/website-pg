"use client";

/** ADR-142 decision 26: every status change of one reseller, who made it (an admin or the dormancy job) and when. */

import { useEffect, useState } from "react";
import Modal from "@/components/common/Modal";
import { DEACTIVATION_REASON } from "@/components/resellers/ResellerStatusCell";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { getReseller, type ResellerRow, type ResellerStatusChange } from "@/lib/resellers";

export default function ResellerStatusHistoryModal({ reseller, onClose }: { reseller: ResellerRow; onClose: () => void }) {
  const [history, setHistory] = useState<ResellerStatusChange[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    getReseller(reseller.id)
      .then((r) => setHistory(r.status_history))
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the history."));
  }, [reseller.id]);

  return (
    <Modal open onClose={onClose} title={<>Status history: {reseller.business_name}</>} size="lg">
      {error && <p className="rounded-lg bg-danger-surface px-3 py-2 text-theme-sm text-danger-ink">{error}</p>}
      {!error && history === null && <p className="text-theme-sm text-ink-subtle">Loading…</p>}
      {history?.length === 0 && <p className="text-theme-sm text-ink-subtle">No change since the account was created.</p>}
      {history !== null && history.length > 0 && (
        <ul className="divide-y divide-border">
          {history.map((c, i) => (
            <li key={i} className="flex flex-wrap justify-between gap-x-4 gap-y-1 py-2 text-theme-sm">
              <span className="text-ink">
                {c.is_active ? "Activated" : `Deactivated ${c.reason ? DEACTIVATION_REASON[c.reason] ?? c.reason : ""}`}
                <span className="text-ink-subtle"> · {c.admin_name ?? "automatic"}</span>
              </span>
              <span className="text-ink-subtle">{formatDateTime(c.at)}</span>
            </li>
          ))}
        </ul>
      )}
    </Modal>
  );
}
