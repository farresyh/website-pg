"use client";

import { useEffect, useState } from "react";
import { ClipList, ClipRow } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { ButtonLink, EmptyState, INPUT, Loading, Notice, PageTitle } from "@/components/clip/kit";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { getClips, type ClipFilters, type ClipRowData, type ClipTab } from "@/lib/clip/api";

/**
 * ADR-148 F4, G6 (FigCraft v2 "05 My clips"): tabs with counts (Held counts under In review),
 * a campaign search, platform chips and sort, all applied on the server.
 */
export default function ClipClipsPage() {
  const { t } = useClip();
  const s = t.site.clips;
  const session = useClipSession();
  const rules = useClipRules();
  const [filters, setFilters] = useState<ClipFilters>({ tab: "all", sort: "newest" });
  const [search, setSearch] = useState("");
  const [data, setData] = useState<{ data: ClipRowData[]; counts: Record<ClipTab, number> } | null>(null);
  const [failed, setFailed] = useState(false);

  // The search waits for typing to pause.
  useEffect(() => {
    const id = setTimeout(() => setFilters((f) => (f.q === search ? f : { ...f, q: search || undefined })), 300);
    return () => clearTimeout(id);
  }, [search]);

  useEffect(() => {
    if (!session) return;
    let live = true;
    (async () => {
      try {
        const result = await getClips(session.token, filters);
        if (live) setData(result);
      } catch {
        if (live) setFailed(true);
      }
    })();
    return () => {
      live = false;
    };
  }, [session, filters]);

  const tabs: { key: ClipTab; label: string }[] = [
    { key: "all", label: s.all },
    { key: "counting", label: t.site.clip.counting },
    { key: "in_review", label: t.site.clip.in_review },
    { key: "final", label: t.site.clip.final },
    { key: "unavailable", label: s.unavailableTab },
  ];
  const chip = (active: boolean) =>
    `rounded-[6px] border-2 px-3 py-1.5 text-sm font-semibold ${active ? "border-pc-ink bg-pc-ink text-pc-page" : "border-pc-ink bg-pc-card text-pc-ink hover:bg-pc-low"}`;

  return (
    <div className="space-y-6">
      <PageTitle title={t.nav.clips} lead={s.lead} action={<ButtonLink href="/campaigns" variant="primary">{t.site.overview.browse}</ButtonLink>} />

      <div className="flex flex-wrap items-center gap-3">
        <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={s.search} aria-label={s.search} className={`${INPUT} max-w-xs`} />
        <div className="flex gap-2" role="group" aria-label={t.site.campaign.platforms}>
          {[
            { key: undefined, label: s.allPlatforms },
            { key: "tiktok", label: "TikTok" },
            { key: "youtube", label: "Shorts" },
          ].map((p) => (
            <button key={p.label} type="button" aria-pressed={filters.platform === p.key} onClick={() => setFilters((f) => ({ ...f, platform: p.key }))} className={chip(filters.platform === p.key)}>
              {p.label}
            </button>
          ))}
        </div>
        <label className="ml-auto flex items-center gap-2 text-sm">
          <span className="font-semibold uppercase tracking-[0.06em] text-pc-muted">{s.sort}</span>
          <select
            value={filters.sort}
            onChange={(e) => setFilters((f) => ({ ...f, sort: e.target.value as ClipFilters["sort"] }))}
            className="h-10 rounded-[6px] border-2 border-pc-ink bg-pc-card px-2 text-sm"
          >
            <option value="newest">{s.sortNewest}</option>
            <option value="views">{s.sortViews}</option>
            <option value="earned">{s.sortEarned}</option>
          </select>
        </label>
      </div>

      <div role="tablist" aria-label={t.nav.clips} className="flex flex-wrap gap-2 border-b-2 border-pc-ink pb-3">
        {tabs.map((tab) => {
          const active = (filters.tab ?? "all") === tab.key;
          return (
            <button key={tab.key} type="button" role="tab" aria-selected={active} onClick={() => setFilters((f) => ({ ...f, tab: tab.key }))} className={chip(active)}>
              {tab.label} <span className="font-pc-mono">({data?.counts[tab.key] ?? 0})</span>
            </button>
          );
        })}
      </div>

      {failed ? (
        <Notice tone="danger">{t.common.networkError}</Notice>
      ) : data === null ? (
        <Loading label={t.common.loading} />
      ) : data.counts.all === 0 ? (
        <EmptyState title={t.site.overview.noClipsTitle} text={t.site.overview.noClipsText} action={<ButtonLink href="/campaigns">{t.site.overview.browse}</ButtonLink>} />
      ) : data.data.length === 0 ? (
        <EmptyState title={s.noMatchTitle} text={s.noMatchText} />
      ) : (
        <ClipList>
          {data.data.map((c) => (
            <ClipRow key={c.id} clip={c} rules={rules} />
          ))}
        </ClipList>
      )}
    </div>
  );
}
