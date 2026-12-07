/**
 * The few pieces every Accounting page repeats, on the ADR-104 tokens
 * (ADR-083 2026-12-07 addendum, decision 12): table cell classes, the
 * table's card, the page header, an error line and the Previous/Next pager.
 */

import type { ReactNode } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";

export const TH = "px-5 py-3 text-start text-theme-xs font-medium text-ink-muted";
export const TD = "px-5 py-3.5 text-theme-sm text-ink-muted";
export const TD_STRONG = "px-5 py-3.5 text-theme-sm font-medium text-ink";
/** A money cell: right-aligned, figures in columns. Use with TH_NUM in the header. */
export const TD_NUM = "px-5 py-3.5 text-end text-theme-sm tabular-nums whitespace-nowrap text-ink";
export const TH_NUM = "px-5 py-3 text-end text-theme-xs font-medium text-ink-muted";
export const LINK = "font-medium text-cyan-ink hover:underline";

export function TableCard({ children, className = "" }: { children: ReactNode; className?: string }) {
  return (
    <div className={`overflow-hidden rounded-lg border border-border bg-surface shadow-xs ${className}`}>
      <div className="max-w-full overflow-x-auto">{children}</div>
    </div>
  );
}

export function PageHeader({ title, back, children, actions }: { title: string; back?: { href: string; label: string }; children?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="mb-5 flex flex-wrap items-start justify-between gap-4">
      <div className="min-w-0">
        {back && (
          <Link href={back.href} className="text-theme-sm font-medium text-cyan-ink hover:underline">
            ← {back.label}
          </Link>
        )}
        <h1 className={`${back ? "mt-1 " : ""}text-page-title font-semibold tracking-tight text-ink`}>{title}</h1>
        {children && <div className="mt-1 max-w-3xl text-theme-sm text-ink-muted">{children}</div>}
      </div>
      {actions}
    </div>
  );
}

export function ErrorNote({ children, className = "" }: { children: ReactNode; className?: string }) {
  return <p className={`rounded-lg bg-danger-surface px-4 py-3 text-theme-sm text-danger-ink ${className}`}>{children}</p>;
}

export function Pager({ page, lastPage, total, onPage }: { page: number; lastPage: number; total: number; onPage: (page: number) => void }) {
  if (lastPage <= 1) return null;
  return (
    <div className="mt-4 flex items-center justify-between text-theme-sm text-ink-muted">
      <span>
        Page {page} of {lastPage} ({total} total)
      </span>
      <div className="flex gap-2">
        <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => onPage(page - 1)}>
          Previous
        </Button>
        <Button size="small" variant="outlined" disabled={page >= lastPage} onClick={() => onPage(page + 1)}>
          Next
        </Button>
      </div>
    </div>
  );
}
