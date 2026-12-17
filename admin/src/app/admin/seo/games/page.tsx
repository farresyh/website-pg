"use client";

/** ADR-029 decision 11 — Game SEO's own list+edit screen, mirroring /admin/vouchers' list-page-plus-edit pattern. */

import { Suspense, useEffect, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import Link from "next/link";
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
import { Input } from "@/components/ui/input";
import { SimpleSelect } from "@/components/ui/select";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { useDebouncedValue } from "@/hooks/useDebouncedValue";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { CONTENT_STATUS_TAG } from "@/components/seo/GameContentEditor";
import { listGameSeo, localeName, type GameSeoListItem, type GameContentStatus } from "@/lib/seo";

const STATUSES: GameContentStatus[] = ["empty", "draft", "published"];

/** "All", then each locale × status, e.g. "English: Empty" → `en:empty` (ADR-140 2026-12-17 addendum). */
function filterOptions(locales: string[]): { value: string; label: string }[] {
  return [
    { value: "", label: "All" },
    ...locales.flatMap((locale) => STATUSES.map((status) => ({ value: `${locale}:${status}`, label: `${localeName(locale)}: ${CONTENT_STATUS_TAG[status].label}` }))),
  ];
}


export default function GameSeoListPage() {
  return (
    <Suspense fallback={<p className="text-sm text-ink-muted">Loading…</p>}>
      <GameSeoListPageInner />
    </Suspense>
  );
}

function GameSeoListPageInner() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const session = useClientSession();
  const [search, setSearch] = useState("");
  const debouncedSearch = useDebouncedValue(search);
  const [filter, setFilter] = useState(searchParams.get("filter") ?? "");

  const list = useListQuery(session ? JSON.stringify({ debouncedSearch, filter }) : null, () =>
    listGameSeo({ search: debouncedSearch || undefined, filter: filter || undefined }),
  );
  const games = list.data;
  // The locales come from the backend's rows; kept once seen, so a filter that matches nothing keeps its options.
  const [locales, setLocales] = useState<string[]>([]);
  const firstRow = games?.[0];
  if (firstRow && locales.length === 0) setLocales(Object.keys(firstRow.content_status));
  const error = listErrorMessage(list.error, "Could not load games.");

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
  }, [router]);

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Game SEO</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Per-game page content (summary, About, FAQ) and its status, plus the meta overrides: title, description, OG image, JSON-LD brand/category and noindex.
        </p>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="w-64">
          <Input placeholder="Search games…" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <div className="w-56">
          <SimpleSelect value={filter} onChange={setFilter} options={filterOptions(locales)} />
        </div>
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={games ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Game</DataTableTHeadCell>
                    {locales.map((locale) => (
                      <DataTableTHeadCell key={locale} className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                        {localeName(locale)}
                      </DataTableTHeadCell>
                    ))}
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Noindex</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const game = item as unknown as GameSeoListItem;

                    return (
                      <DataTableRow key={game.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{game.name}</DataTableCell>
                        {locales.map((locale) => {
                          const status = CONTENT_STATUS_TAG[game.content_status[locale] ?? "empty"];
                          return (
                            <DataTableCell key={locale} className="px-5 py-4 text-theme-sm">
                              <Tag severity={status.severity}>{status.label}</Tag>
                            </DataTableCell>
                          );
                        })}
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          {game.no_index ? <Tag severity="secondary">Noindex</Tag> : <span className="text-ink-subtle">—</span>}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Link href={`/admin/seo/games/${game.id}`} className="text-cyan-ink hover:underline">
                            Edit
                          </Link>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {games?.length === 0 && <p className="p-6 text-center text-sm text-ink-muted">No games match.</p>}
        </div>
      </div>
    </div>
  );
}
