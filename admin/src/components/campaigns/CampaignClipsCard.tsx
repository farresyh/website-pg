"use client";

/**
 * ADR-148 decision 44, S12: the campaign's PekanClip clips with their counted views and what
 * each earned (net of reversals). An unavailable clip can be restored; it is credited again at
 * once, and refused when the budget left cannot cover it.
 */

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { RebateTable, TD, TD_STRONG } from "@/components/rebate/RebateTable";
import { ApiError } from "@/lib/api-client";
import { rm } from "@/lib/campaigns";
import { PLATFORM_LABEL } from "@/lib/clip-terms";
import { listCampaignClips, restoreClip, sendClipToReview, type CampaignClip, type ClipStatusView } from "@/lib/clips";

const STATUS: Record<ClipStatusView, { label: string; severity: "success" | "info" | "warn" | "danger" | "secondary" }> = {
  counting: { label: "Counting", severity: "info" },
  in_review: { label: "In review", severity: "warn" },
  held: { label: "Held", severity: "warn" },
  final: { label: "Final", severity: "success" },
  unavailable: { label: "Unavailable", severity: "secondary" },
  rejected: { label: "Rejected", severity: "danger" },
};

export default function CampaignClipsCard({ campaignId }: { campaignId: number }) {
  const [clips, setClips] = useState<CampaignClip[] | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(() => {
    listCampaignClips(campaignId)
      .then((page) => setClips(page.data))
      .catch(() => setClips([]));
  }, [campaignId]);

  useEffect(load, [load]);

  async function act(clip: CampaignClip, action: "restore" | "review") {
    setBusy(clip.id);
    try {
      if (action === "restore") {
        await restoreClip(clip.id);
        notify.success("Clip restored", `${clip.clipper.display_name}'s earnings are credited again.`);
      } else {
        await sendClipToReview(clip.id);
        notify.success("Sent to review", "Decide it in Clip Review.");
      }
      load();
    } catch (err) {
      notify.error("Not done", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(null);
    }
  }

  return (
    <RebateTable
      title={<h2 className="text-base font-semibold text-ink">PekanClip clips</h2>}
      headers={["Clipper", "Clip", "Status", "Views counted", "Earned", ""]}
      rows={clips ?? []}
      empty={clips === null ? "Loading…" : "No clips yet."}
      cells={(c) => [
        [TD_STRONG, <>{c.clipper.display_name} <span className="font-normal text-ink-subtle">({c.clipper.country})</span></>],
        [TD, c.video_url ? <a href={c.video_url} target="_blank" rel="noopener noreferrer" className="text-brand-600 hover:underline">{PLATFORM_LABEL[c.platform]} ↗</a> : PLATFORM_LABEL[c.platform]],
        [TD, <span key="s">
          <Tag severity={STATUS[c.status].severity}>{STATUS[c.status].label}</Tag>
          {c.counting_day !== null && <span className="ml-2 text-theme-xs text-ink-subtle">day {c.counting_day} of 30</span>}
          {c.status_reason && <span className="block text-theme-xs text-danger-ink">{c.status_reason}</span>}
        </span>],
        [TD, c.counted_views.toLocaleString()],
        [TD_STRONG, rm(c.earned_sen)],
        [TD, c.status === "unavailable"
          ? <Button size="small" variant="outlined" disabled={busy === c.id} onClick={() => void act(c, "restore")}>Restore</Button>
          : c.status === "counting" || c.status === "final"
            ? <Button size="small" variant="text" disabled={busy === c.id} onClick={() => void act(c, "review")}>Send to review</Button>
            : null],
      ]}
    />
  );
}
