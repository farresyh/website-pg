"use client";

/**
 * Purchase Balance → Billing (ADR-131 2026-11-26 addendum): every Add
 * Balance (portal or WhatsApp bot, in any state) and every bank transfer an
 * admin credited, newest first, each paid one with its receipt.
 */

import { useEffect, useState } from "react";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { getBilling } from "@/lib/reseller-portal";
import type { Paginated } from "@/lib/portal";
import type { BillingPayment } from "@/lib/billing";
import { CardHead, ErrorNote, Panel } from "@/components/composites";
import BillingTable from "@/components/money/BillingTable";
import { saveReceipt } from "@/components/money/receipt";

export default function BalanceBillingPage() {
  const [payments, setPayments] = useState<Paginated<BillingPayment> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [page, setPage] = useState(1);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;
    let cancelled = false;
    getBilling(session.token, page)
      .then((result) => {
        if (cancelled) return;
        setPayments(result);
        setError(null);
      })
      .catch((err: unknown) => !cancelled && setError(err instanceof ApiError ? err.message : "Could not load your billing history."));
    return () => {
      cancelled = true;
    };
  }, [page]);

  return (
    <div>
      {error && <ErrorNote message={error} />}
      <Panel>
        <CardHead
          title="Billing"
          description="Every payment to your Purchase Balance, newest first. A payment that did not go through was not charged."
          divided
        />
        <BillingTable payments={payments} onPage={setPage} onReceipt={saveReceipt} />
      </Panel>
    </div>
  );
}
