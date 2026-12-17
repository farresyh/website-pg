"use client";

/**
 * ADR-029 decision 4 / addendum 2 decision 17 — a computed checklist +
 * Recommendations panel, never a weighted score (explicitly rejected).
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { Tag } from "@/components/ui/tag";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { getSeoOverview, type SeoOverview } from "@/lib/seo";

export default function SeoOverviewPage() {
  const router = useRouter();
  const session = useClientSession();
  const [data, setData] = useState<SeoOverview | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    getSeoOverview()
      .then(setData)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load SEO overview."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (error) {
    return <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>;
  }

  if (!session || !data) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">SEO Overview</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Coverage checklist across the catalog and storefront — not a scored grade.
        </p>
      </div>

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-5">
        <StatCard label="Tracked Games" value={data.games.total} />
        {data.games.by_locale.map((row) => (
          <StatCard key={row.locale} label={`Content published · ${row.regions}`} value={`${row.published} / ${data.games.total}`} />
        ))}
        <StatCard label="Redirects" value={data.redirects.total} />
        <div className="rounded-lg border border-border bg-surface shadow-xs p-4">
          <p className="text-theme-xs text-ink-muted">Sitemap ({data.sitemap_url_count} URLs)</p>
          <a href={data.sitemap_url} target="_blank" rel="noreferrer" className="mt-1 block text-sm font-medium text-cyan-ink hover:underline">
            View /sitemap.xml
          </a>
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <h2 className="mb-4 text-sm font-semibold text-ink">Recommendations</h2>
        {data.recommendations.length === 0 ? (
          <p className="text-sm text-ink-muted">Nothing outstanding — every tracked game has published page content in every language.</p>
        ) : (
          <ul className="space-y-3">
            {data.recommendations.map((rec, i) => (
              <li key={i} className="flex items-center justify-between gap-4 rounded-lg border border-border px-4 py-3">
                <div className="flex items-center gap-3">
                  <Tag severity={rec.severity === "warning" ? "warn" : "info"}>
                    {rec.severity === "warning" ? "Warning" : "Info"}
                  </Tag>
                  <span className="text-sm text-ink">{rec.message}</span>
                </div>
                <Link href={rec.link} className="text-sm font-medium text-cyan-ink hover:underline">
                  Fix Now
                </Link>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
}

function StatCard({ label, value }: { label: string; value: number | string }) {
  return (
    <div className="rounded-lg border border-border bg-surface shadow-xs p-4">
      <p className="text-theme-xs text-ink-muted">{label}</p>
      <p className="mt-1 text-lg font-semibold text-ink">{value}</p>
    </div>
  );
}
