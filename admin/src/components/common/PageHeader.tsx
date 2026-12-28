"use client";

import type { ReactNode } from "react";
import { Button } from "@/components/ui/button";

interface PageHeaderProps {
  title: string;
  description: ReactNode;
  /** When the rows on screen arrived; the label waits for the first load. */
  updatedAt: Date | null;
  onRefresh: () => void;
  /** The page's own buttons, after Refresh. */
  children?: ReactNode;
}

/** The title row of /admin/orders (the benchmark): title and one line on the left; Updated, Refresh and the page's buttons on the right. */
export default function PageHeader({ title, description, updatedAt, onRefresh, children }: PageHeaderProps) {
  return (
    <div className="mb-6 flex flex-wrap items-start justify-between gap-3 lg:flex-nowrap lg:gap-8">
      <div className="min-w-0">
        <h1 className="text-page-title font-semibold text-ink">{title}</h1>
        <p className="mt-1 max-w-3xl text-sm text-ink-muted">{description}</p>
      </div>
      <div className="flex flex-wrap items-center gap-3 lg:shrink-0">
        {updatedAt && (
          <span className="flex items-center gap-1.5 text-theme-xs text-ink-muted">
            <span className="size-1.5 rounded-full bg-success-ink" />
            Updated {updatedAt.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}
          </span>
        )}
        <Button size="small" variant="outlined" onClick={onRefresh}>
          Refresh
        </Button>
        {children}
      </div>
    </div>
  );
}
