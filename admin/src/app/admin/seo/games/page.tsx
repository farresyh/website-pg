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
import { listGameSeo, type GameSeoListItem, type GameContentStatus } from "@/lib/seo";

const FILTER_OPTIONS: { value: string; label: string }[] = [
  { value: "", label: "All" },
  { value: "empty", label: "Empty" },
  { value: "draft", label: "Draft" },
  { value: "published", label: "Published" },
];

const STATUS_TAG: Record<GameContentStatus, { severity: "success" | "warn" | "danger"; label: string }> = {
  published: { severity: "success", label: "Published" },
  draft: { severity: "warn", label: "Draft" },
  empty: { severity: "danger", label: "Empty" },
};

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
    listGameSeo({ search: debouncedSearch || undefined, filter: (filter || undefined) as GameContentStatus | undefined }),
  );
  const games = list.data;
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
        <div className="w-48">
          <SimpleSelect value={filter} onChange={setFilter} options={FILTER_OPTIONS} />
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
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Last published</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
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
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{game.content_published_at ? new Date(game.content_published_at).toLocaleDateString("en-GB") : "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={STATUS_TAG[game.content_status].severity}>{STATUS_TAG[game.content_status].label}</Tag>
                        </DataTableCell>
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
