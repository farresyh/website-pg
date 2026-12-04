"use client";

/**
 * ADR-083 2026-12-04 addendum, decision 10: every balance reading for one
 * supplier: what the supplier said, what our ledger said at the same
 * instant, and why a reading was or wasn't compared. Read-only; a
 * correction is made on the Funding History page.
 */

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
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
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { OptionSelect } from "@/components/ui/option-select";
import { Tag } from "@/components/ui/tag";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import {
  formatReadingTime,
  getSupplierBalanceReadings,
  READING_OUTCOME_LABEL,
  READING_SOURCE_LABEL,
  type SupplierBalanceReading,
} from "@/lib/supplier-transfers";

const TH = "px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400";
const TD = "px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400";

const OUTCOME_OPTIONS = [
  { label: "All", value: "" },
  ...Object.entries(READING_OUTCOME_LABEL).map(([value, label]) => ({ label, value })),
];

function amount(value: string | null, currency: string): string {
  if (value === null) return "—";
  const decimals = currency === "IDR" ? 0 : 2;

  return Number(value).toLocaleString("en-MY", { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

export default function SupplierBalanceReadingsPage() {
  const router = useRouter();
  const session = useClientSession();
  const params = useParams<{ id: string }>();
  const supplierId = Number(params.id);

  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [outcome, setOutcome] = useState("");
  // What the list shows: the filters as last applied, and the page.
  const [applied, setApplied] = useState({ from: "", to: "", outcome: "", page: 1 });
  const { data: page, loading, error } = useListQuery(session ? JSON.stringify({ supplierId, ...applied }) : null, () =>
    getSupplierBalanceReadings(supplierId, {
      from: applied.from || undefined,
      to: applied.to || undefined,
      outcome: applied.outcome || undefined,
      page: applied.page,
    }),
  );

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
  }, [router]);

  const errorText = error ? (error instanceof ApiError ? error.message : "Could not load the readings.") : null;
  const currency = page?.supplier.currency ?? "";


  return (
    <div>
      <div className="mb-6">
        <Link href="/admin/accounting/suppliers" className="text-theme-sm text-brand-500 hover:underline">
          ← Back to Supplier Funding
        </Link>
        <h1 className="mt-2 text-xl font-semibold text-gray-800 dark:text-white/90">{page?.supplier.name ?? "Supplier"} — Balance Readings</h1>
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
          Read every {page?.supplier.interval_minutes ?? 60} minutes and after every transfer you record. Each row is the supplier&apos;s balance and our
          ledger at the same moment. Only a &quot;Compared&quot; reading is checked for drift, and drift needs the same difference on two compared
          readings in a row.
        </p>
      </div>

      <div className="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-gray-200 p-4 dark:border-gray-800">
        <div>
          <Label htmlFor="br_from">From</Label>
          <Input id="br_from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="br_to">To</Label>
          <Input id="br_to" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="br_outcome">Outcome</Label>
          <OptionSelect id="br_outcome" ariaLabel="Outcome" value={outcome} options={OUTCOME_OPTIONS} onChange={setOutcome} className="min-w-[12rem]" />
        </div>
        <Button size="small" onClick={() => setApplied({ from, to, outcome, page: 1 })}>Filter</Button>
      </div>

      {errorText && <p className="mb-4 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{errorText}</p>}

      <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={page?.data ?? []} dataKey="id" loading={loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={TH}>Time (MYT)</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Supplier ({currency})</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Our ledger</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Difference</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Outcome</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {({ item }) => {
                    const r = item as unknown as SupplierBalanceReading;
                    return (
                      <DataTableRow key={r.id}>
                        <DataTableCell className={TD}>
                          {formatReadingTime(r.taken_at)}
                          <span className="block text-theme-xs text-ink-subtle">{READING_SOURCE_LABEL[r.source]}</span>
                        </DataTableCell>
                        <DataTableCell className={TD}>{amount(r.reported_balance, currency)}</DataTableCell>
                        <DataTableCell className={TD}>{amount(r.ledger_balance, currency)}</DataTableCell>
                        <DataTableCell className={TD}>
                          {amount(r.difference, currency)}
                          {r.is_drifted && <Tag severity="warn" className="ml-2">Drift</Tag>}
                        </DataTableCell>
                        <DataTableCell className={TD}>
                          {READING_OUTCOME_LABEL[r.outcome]}
                          {r.in_flight.length > 0 && <span className="block text-theme-xs text-ink-subtle">In flight: {r.in_flight.join(", ")}</span>}
                          {r.note && <span className="block text-theme-xs text-ink-subtle">{r.note}</span>}
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {!loading && page?.data.length === 0 && <p className="px-5 py-6 text-center text-theme-sm text-ink-subtle">No readings in this range.</p>}
        </div>
      </div>

      {page && page.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-theme-sm text-gray-500 dark:text-gray-400">
          <span>
            Page {page.current_page} of {page.last_page} ({page.total} total)
          </span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page.current_page <= 1} onClick={() => setApplied((a) => ({ ...a, page: page.current_page - 1 }))}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={page.current_page >= page.last_page} onClick={() => setApplied((a) => ({ ...a, page: page.current_page + 1 }))}>
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}
