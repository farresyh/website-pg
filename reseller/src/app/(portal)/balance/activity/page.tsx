"use client";

/**
 * Purchase Balance → Activity: every movement in and out of the balance,
 * newest first, with a receipt button on each paid top-up (ADR-131
 * decision 9, kept by the 2026-11-26 addendum).
 */

import { useEffect, useState } from "react";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { getWallet, type WalletResponse } from "@/lib/reseller-portal";
import { CardHead, ErrorNote, Panel } from "@/components/composites";
import LedgerTable from "@/components/money/LedgerTable";
import { saveReceipt } from "@/components/money/receipt";

export default function BalanceActivityPage() {
  const [entries, setEntries] = useState<WalletResponse["entries"] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [page, setPage] = useState(1);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;
    let cancelled = false;
    getWallet(session.token, page)
      .then((result) => {
        if (cancelled) return;
        setEntries(result.entries);
        setError(null);
      })
      .catch((err: unknown) => !cancelled && setError(err instanceof ApiError ? err.message : "Could not load your balance activity."));
    return () => {
      cancelled = true;
    };
  }, [page]);

  return (
    <div>
      {error && <ErrorNote message={error} />}
      <Panel>
        <CardHead title="Activity" description="Every movement in and out of your balance, newest first." divided />
        <LedgerTable entries={entries} onPage={setPage} empty="No Purchase Balance activity yet." onReceipt={saveReceipt} />
      </Panel>
    </div>
  );
}
