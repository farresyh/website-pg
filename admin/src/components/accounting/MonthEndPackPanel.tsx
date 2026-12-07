"use client";

/**
 * ADR-083 2026-11-25 addendum, decision 1: the closed month's pack for the
 * outside accountant. Built in the background after the close, and again
 * (as the next version) when proof is added late or on a rebuild.
 */

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { downloadMonthEndPack, rebuildMonthEndPack, type MonthEndPack } from "@/lib/accounting-summary";

interface Props {
  closeId: number;
  period: string;
  pack: MonthEndPack | null;
  onChanged: () => Promise<void> | void;
}

export function MonthEndPackPanel({ closeId, period, pack, onChanged }: Props) {
  const [busy, setBusy] = useState(false);

  async function act(action: () => Promise<unknown>, failure: string) {
    setBusy(true);
    try {
      await action();
    } catch (err) {
      notify.stickyError(failure, err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(false);
      await onChanged();
    }
  }

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          {pack && <p className="text-theme-sm font-medium text-ink">Version {pack.version}</p>}
        </div>
        <div className="flex items-center gap-2">
          {pack?.status === "ready" && (
            <Button size="small" disabled={busy} onClick={() => act(() => downloadMonthEndPack(pack, period), "Could not download the pack")}>
              Download ZIP
            </Button>
          )}
          {pack?.status === "pending" && <Tag severity="info">Building…</Tag>}
          {(pack === null || pack.status !== "pending") && (
            <Button size="small" variant="outlined" disabled={busy} onClick={() => act(() => rebuildMonthEndPack(closeId).then(() => notify.success("Pack queued", "Refresh in a minute.")), "Could not queue the pack")}>
              {pack === null ? "Build pack" : "Rebuild"}
            </Button>
          )}
        </div>
      </div>
      {pack?.status === "failed" && (
        <p className="mt-2 rounded-lg bg-danger-surface px-3 py-2 text-theme-xs text-danger-ink">
          Version {pack.version} could not be built: {pack.error}
        </p>
      )}
      {pack?.status === "ready" && pack.reason !== "Month closed" && (
        <p className="mt-2 text-theme-xs text-ink-muted">This version: {pack.reason}.</p>
      )}
    </div>
  );
}
