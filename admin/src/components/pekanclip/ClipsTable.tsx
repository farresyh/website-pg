"use client";

/**
 * ADR-148 decision 44, S12, K8, W10: PekanClip clips with their counted views and what each
 * earned (net of reversals), across campaigns or for one. A super admin can restore an
 * unavailable clip (credited again at once, refused when the budget left cannot cover it) or
 * send a live one to review; the API refuses anyone else, so others see no buttons.
 */

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import { ApiError } from "@/lib/api-client";
import { rm } from "@/lib/campaigns";
import { PLATFORM_LABEL } from "@/lib/clip-terms";
import { useClientSession } from "@/hooks/useClientSession";
import { listClips, restoreClip, sendClipToReview, type CampaignClip, type ClipQueuePage, type ClipStatusView } from "@/lib/clips";

const STATUS: Record<ClipStatusView, { label: string; severity: "success" | "info" | "warn" | "danger" | "secondary" }> = {
  counting: { label: "Counting", severity: "info" },
  in_review: { label: "In review", severity: "warn" },
  held: { label: "Held", severity: "warn" },
  final: { label: "Final", severity: "success" },
  unavailable: { label: "Unavailable", severity: "secondary" },
  rejected: { label: "Rejected", severity: "danger" },
};

export default function ClipsTable({ campaignId, clipperId }: { campaignId?: number; clipperId?: number }) {
  const session = useClientSession();
  const superAdmin = session?.role === "super_admin";
  const [page, setPage] = useState(1);
  const [clips, setClips] = useState<CampaignClip[] | null>(null);
  const [meta, setMeta] = useState<ClipQueuePage["meta"] | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(() => {
    listClips({ campaign_id: campaignId, clipper_id: clipperId }, page)
      .then((res) => {
        setClips(res.data);
        setMeta(res.meta);
      })
      .catch(() => setClips([]));
  }, [campaignId, clipperId, page]);

  useEffect(load, [load]);

  async function act(clip: CampaignClip, action: "restore" | "review") {
    setBusy(clip.id);
    try {
      if (action === "restore") {
        await restoreClip(clip.id);
        notify.success("Clip restored", `${clip.clipper.display_name}'s earnings are credited again.`);
      } else {
        await sendClipToReview(clip.id);
        notify.success("Sent to review", "Decide it under Review.");
      }
      load();
    } catch (err) {
      notify.error("Not done", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(null);
    }
  }

  return (
    <>
      <CardTable
        title={<h2 className="text-base font-semibold text-ink">{meta ? `${meta.total} clips` : "Clips"}</h2>}
        headers={["Clipper", "Campaign", "Clip", "Status", "Views counted", "Earned", ""]}
        rows={clips ?? []}
        empty={clips === null ? "Loading…" : "No clips yet."}
        cells={(c) => [
          [TD_STRONG, <>{c.clipper.display_name} <span className="font-normal text-ink-subtle">({c.clipper.country})</span></>],
          [TD, <Link key="c" href={`/admin/campaigns/${c.campaign.id}`} className="text-cyan-ink hover:underline">{c.campaign.title ?? `Campaign #${c.campaign.id}`}</Link>],
          [TD, c.video_url ? <a href={c.video_url} target="_blank" rel="noopener noreferrer" className="text-cyan-ink hover:underline">{PLATFORM_LABEL[c.platform]} ↗</a> : PLATFORM_LABEL[c.platform]],
          [TD, <span key="s">
            <Tag severity={STATUS[c.status].severity}>{STATUS[c.status].label}</Tag>
            {c.counting_day !== null && <span className="ml-2 text-theme-xs text-ink-subtle">day {c.counting_day} of 30</span>}
            {c.status_reason && <span className="block text-theme-xs text-danger-ink">{c.status_reason}</span>}
          </span>],
          [TD, <span key="v">
            {c.counted_views?.toLocaleString() ?? "—"}
            {c.counted_views !== null && c.counted_views < c.min_views && <span className="block text-theme-xs text-ink-subtle">needs {c.min_views.toLocaleString()}</span>}
          </span>],
          [TD_STRONG, <span key="e">
            {rm(c.earned_sen)}
            {c.max_per_clip_sen > 0 && c.earned_sen >= c.max_per_clip_sen && <span className="block text-theme-xs font-normal text-ink-subtle">cap reached</span>}
          </span>],
          [TD, !superAdmin ? null : c.status === "unavailable"
            ? <Button size="small" variant="outlined" disabled={busy === c.id} onClick={() => void act(c, "restore")}>Restore</Button>
            : c.status === "counting" || c.status === "final"
              ? <Button size="small" variant="text" disabled={busy === c.id} onClick={() => void act(c, "review")}>Send to review</Button>
              : null],
        ]}
      />
      {meta && meta.last_page > 1 && (
        <div className="mt-4 flex items-center justify-end gap-2 text-sm text-ink-muted">
          <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Previous</Button>
          <span>Page {meta.current_page} of {meta.last_page}</span>
          <Button size="small" variant="outlined" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</Button>
        </div>
      )}
    </>
  );
}
