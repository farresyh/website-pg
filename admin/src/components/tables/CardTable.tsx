"use client";

/**
 * A table in a card, on the components/ui DataTable kit with the /admin/orders
 * cell spacing (ADR-038, the style benchmark): the same card, header row and
 * empty state for the rebate, Affiliates and Resellers screens and PekanClip.
 */

import type { ReactNode } from "react";
import {
  DataTable,
  DataTableCell,
  DataTableRow,
  DataTableTable,
  DataTableTableContainer,
  DataTableTBody,
  DataTableTHead,
  DataTableTHeadCell,
  DataTableTHeadRow,
} from "@/components/ui/datatable";

const TH = "px-5 py-3 text-start text-theme-xs font-medium text-ink-muted";
export const TD = "px-5 py-4 text-theme-sm text-ink-muted";
export const TD_STRONG = "px-5 py-4 text-theme-sm font-medium text-ink";

interface Props<T extends { id: number | string }> {
  title?: ReactNode;
  headers: ReactNode[];
  rows: T[];
  /** Shown when there are no rows. */
  empty?: string;
  /** The cells of one row, in header order: each a [className, content] pair. */
  cells: (row: T) => [string, ReactNode][];
  /** Space around the card, or its shadow. */
  className?: string;
  /** From `useListQuery`: skeleton rows on the first load, dimmed rows on a reload. */
  loading?: boolean;
}

export function CardTable<T extends { id: number | string }>({ title, headers, rows, empty, cells, className = "mb-6", loading = false }: Props<T>) {
  return (
    <section className={`overflow-hidden rounded-lg border border-border bg-surface ${className}`}>
      {title && <div className="border-b border-border px-5 py-3.5">{title}</div>}
      <div className="max-w-full overflow-x-auto">
        <DataTable data={rows as unknown as Record<string, unknown>[]} dataKey="id" loading={loading}>
          <DataTableTableContainer>
            <DataTableTable>
              <DataTableTHead className="border-b border-border">
                <DataTableTHeadRow>
                  {headers.map((h, i) => (
                    <DataTableTHeadCell key={i} className={TH}>{h}</DataTableTHeadCell>
                  ))}
                </DataTableTHeadRow>
              </DataTableTHead>
              <DataTableTBody className="divide-y divide-border">
                {({ item }) => {
                  const row = item as unknown as T;
                  return (
                    <DataTableRow key={row.id}>
                      {cells(row).map(([className, content], i) => (
                        <DataTableCell key={i} className={className}>{content}</DataTableCell>
                      ))}
                    </DataTableRow>
                  );
                }}
              </DataTableTBody>
            </DataTableTable>
          </DataTableTableContainer>
        </DataTable>
        {empty && !loading && rows.length === 0 && <p className="p-6 text-center text-sm text-ink-muted">{empty}</p>}
      </div>
    </section>
  );
}
