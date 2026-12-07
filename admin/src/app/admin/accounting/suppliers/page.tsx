"use client";

/**
 * ADR-083 decision 2 (PR-1): "Record Supplier Transfer" entry point —
 * pick a supplier, then open its funding ledger (`SupplierTransferModal`).
 * Deliberately under `/admin/accounting`, not `/middleware` — a
 * bookkeeping screen, not supplier-integration config (that stays at
 * `/middleware/suppliers`, ADR-046). Reuses `listSuppliers()` purely as a
 * read-only picker; no supplier CRUD lives here.
 */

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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { listSuppliers, supplierDisplayBalance, type Supplier } from "@/lib/suppliers";
import { formatReadingTime, getLatestBalanceReadings, READING_OUTCOME_LABEL, type SupplierBalanceReading } from "@/lib/supplier-transfers";
import { ErrorNote, PageHeader, TD, TD_NUM, TD_STRONG, TH, TH_NUM, TableCard } from "@/components/accounting/kit";
import { Pending } from "@/components/reports/ReportKit";
import SupplierTransferModal from "@/components/accounting/SupplierTransferModal";

export default function AccountingSuppliersPage() {
  const router = useRouter();
  const session = useClientSession();
  const [suppliers, setSuppliers] = useState<Supplier[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [ledgerTarget, setLedgerTarget] = useState<Supplier | null>(null);
  const [readings, setReadings] = useState<Record<string, SupplierBalanceReading>>({});

  function refresh() {
    getLatestBalanceReadings().then((r) => setReadings(r.data)).catch(() => {});
    return listSuppliers()
      .then(setSuppliers)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load suppliers."));
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (error && !suppliers) {
    return <ErrorNote>{error}</ErrorNote>;
  }

  if (!session || !suppliers) {
    return <Pending error={null} />;
  }

  return (
    <div>
      <PageHeader title="Supplier Funding" back={{ href: "/admin/accounting", label: "Accounting" }}>
        Every transfer into a supplier&apos;s prepaid account, and its funding ledger in the supplier&apos;s currency.
        Supplier settings stay under Middleware → Suppliers.
      </PageHeader>

      {error && (
        <ErrorNote className="mb-4">{error}</ErrorNote>
      )}

      <TableCard>
          <DataTable data={suppliers} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={TH}>Supplier</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Currency</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Balance</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Last reading</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Status</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const s = item as unknown as Supplier;
                    return (
                      <DataTableRow key={s.id}>
                        <DataTableCell className={TD_STRONG}>{s.name}</DataTableCell>
                        <DataTableCell className={TD}>{s.currency}</DataTableCell>
                        <DataTableCell className={TD_NUM}>{supplierDisplayBalance(s)}</DataTableCell>
                        <DataTableCell className={TD}>
                          <LastReading reading={readings[String(s.id)]} currency={s.currency} isApiBacked={s.is_api_backed} />
                        </DataTableCell>
                        <DataTableCell className={TD}>
                          <Tag severity={s.is_active ? "success" : "secondary"}>{s.is_active ? "active" : "inactive"}</Tag>
                        </DataTableCell>
                        <DataTableCell className={TD}>
                          <div className="flex gap-2">
                            <Button size="small" variant="outlined" onClick={() => setLedgerTarget(s)}>
                              Funding Ledger
                            </Button>
                            {s.is_api_backed && (
                              <Button size="small" variant="outlined" onClick={() => router.push(`/admin/accounting/suppliers/${s.id}/readings`)}>
                                Readings
                              </Button>
                            )}
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {suppliers.length === 0 && (
            <p className="px-5 py-6 text-center text-theme-sm text-ink-muted">
              No suppliers yet — add one under Middleware → Suppliers first.
            </p>
          )}
      </TableCard>

      {ledgerTarget && (
        <SupplierTransferModal
          isOpen={!!ledgerTarget}
          onClose={() => setLedgerTarget(null)}
          supplier={ledgerTarget}
        />
      )}
    </div>
  );
}

function formatAmount(amount: string, currency: string): string {
  const decimals = currency === "IDR" ? 0 : 2;

  return Number(amount).toLocaleString("en-MY", { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

/** ADR-083 2026-12-04 addendum, decision 10: the supplier's balance and our ledger at the same instant. */
function LastReading({ reading, currency, isApiBacked }: { reading: SupplierBalanceReading | undefined; currency: string; isApiBacked: boolean }) {
  if (!isApiBacked) return <span className="text-ink-muted">Ledger only</span>;
  if (!reading) return <span className="text-ink-muted">No reading yet</span>;

  return (
    <div>
      {reading.reported_balance !== null ? (
        <span className="text-ink">
          {currency} {formatAmount(reading.reported_balance, currency)} vs ledger {formatAmount(reading.ledger_balance, currency)}
        </span>
      ) : (
        <span className="text-ink">Could not read</span>
      )}
      <span className="block text-theme-xs text-ink-muted">
        {formatReadingTime(reading.taken_at)} · {READING_OUTCOME_LABEL[reading.outcome]}
        {reading.is_drifted && <Tag severity="warn" className="ml-2">Drift</Tag>}
      </span>
    </div>
  );
}
