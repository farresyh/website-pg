"use client";

/**
 * ADR-148 decision 30, consent addendum C5, W10: PekanClip clips waiting for a person (the panel's home). A clip keeps
 * counting while it waits; its earnings are paid only after approval. Oldest first. Any admin
 * may review (ops work, like the Manual Queue).
 */

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { useClientSession } from "@/hooks/useClientSession";
import { PLATFORM_LABEL } from "@/lib/clip-terms";
import { REASON_LABEL, askClipLabel, likeRate, listClipQueue, type ClipQueuePage, type ClipQueueItem } from "@/lib/clips";
import ClipReviewDialog from "@/components/clips/ClipReviewDialog";

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : "—");

export default function ClipReviewPage() {
  const session = useClientSession();
  const [page, setPage] = useState(1);
  const [queue, setQueue] = useState<ClipQueuePage | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [asking, setAsking] = useState<number | null>(null);
  const [open, setOpen] = useState<{ item: ClipQueueItem; decision: "approve" | "reject" } | null>(null);

  const load = useCallback(() => {
    return listClipQueue(page)
      .then((q) => {
        setQueue(q);
        setError(null);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the queue."));
  }, [page]);

  useEffect(() => {
    if (session) void load();
  }, [session, load]);

  async function askLabel(item: ClipQueueItem) {
    setAsking(item.clip_id);
    try {
      await askClipLabel(item.clip_id);
      notify.success("Clipper asked", `${item.clipper.display_name} is emailed how to turn the label on. The clip stays here.`);
      await load();
    } catch (err) {
      notify.error("Not sent", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setAsking(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Clip Review</h1>
          <p className="mt-1 text-sm text-ink-muted">
            PekanClip clips waiting for a person. Open each clip on the platform, check the disclosure label, the brief, and
            whether likes and comments look normal for its views (very few likes, or a “Promoted” label, means bought views).
            If only the disclosure label is missing, ask the clipper to turn it on: a rejection is final.
          </p>
        </div>
        <Button size="small" variant="outlined" className="ml-4 shrink-0" onClick={() => void load()}>Refresh</Button>
      </div>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {queue === null && !error && <p className="text-sm text-ink-muted">Loading…</p>}
      {queue?.data.length === 0 && (
        <p className="rounded-lg border border-border bg-surface p-6 text-center text-sm text-ink-muted">Nothing waiting.</p>
      )}

      <ul className="space-y-3">
        {queue?.data.map((item) => (
          <li key={item.review_id} className="rounded-lg border border-border bg-surface p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="space-y-1 text-sm">
                <p className="font-medium text-ink">
                  {item.clipper.display_name} <span className="text-ink-subtle">({item.clipper.country})</span>{" "}
                  {item.reasons.map((r) => (
                    <Tag key={r} severity="info">{REASON_LABEL[r]}</Tag>
                  ))}{" "}
                  {item.earlier_reviews > 0 && <Tag severity="secondary">Reviewed before</Tag>}{" "}
                  {item.label_asked_at && <Tag severity="warn">Label asked {when(item.label_asked_at)}</Tag>}{" "}
                  {item.status === "held" && <Tag severity="warn">Held: earns nothing until approved</Tag>}
                  {item.status === "unavailable" && <Tag severity="secondary">Unavailable: approving does not restore it</Tag>}
                  {item.status === "rejected" && <Tag severity="danger">Rejected</Tag>}
                </p>
                <p className="text-ink-muted">
                  {item.campaign.title ?? "—"} · needs <span className="font-mono">{item.campaign.hashtags.join(" ")}</span> · {PLATFORM_LABEL[item.platform]} · {item.account ?? "—"}
                </p>
                <p className="text-ink-muted">
                  {item.video_url ? (
                    <a href={item.video_url} target="_blank" rel="noopener noreferrer" className="text-cyan-ink hover:underline">Open the clip ↗</a>
                  ) : "—"}
                </p>
                <p className="text-ink-muted">
                  {item.counted_views?.toLocaleString() ?? "—"} views counted
                  <LastCheck check={item.latest_check} />
                </p>
                <p className="text-theme-xs text-ink-subtle">
                  Posted {when(item.posted_at)} · submitted {when(item.submitted_at)} · disclosure declared {when(item.declared_at)}
                </p>
              </div>
              <div className="flex gap-2">
                {/* B5: clearing a hold credits money, so only a super admin approves a held clip. */}
                {(item.status !== "held" || session?.role === "super_admin") && (
                  <Button size="small" onClick={() => setOpen({ item, decision: "approve" })}>Approve</Button>
                )}
                {!item.label_asked_at && (item.status === "in_review" || item.status === "held") && (
                  <Button size="small" variant="outlined" disabled={asking !== null} onClick={() => void askLabel(item)}>Ask to fix label</Button>
                )}
                <Button size="small" variant="outlined" severity="danger" onClick={() => setOpen({ item, decision: "reject" })}>Reject</Button>
              </div>
            </div>
          </li>
        ))}
      </ul>

      {queue && queue.meta.last_page > 1 && (
        <div className="mt-4 flex items-center justify-end gap-2 text-sm text-ink-muted">
          <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Previous</Button>
          <span>Page {queue.meta.current_page} of {queue.meta.last_page}</span>
          <Button size="small" variant="outlined" disabled={page >= queue.meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</Button>
        </div>
      )}

      <ClipReviewDialog
        item={open?.item ?? null}
        decision={open?.decision ?? "approve"}
        onClose={() => setOpen(null)}
        onDone={() => {
          setOpen(null);
          void load();
        }}
      />
    </div>
  );
}

/** C6: a risk signal beside the public page, never a verdict (TikTok's grant, condition 3). */
function LastCheck({ check }: { check: ClipQueueItem["latest_check"] }) {
  const rate = likeRate(check);
  if (!check || rate === null) return null;
  return <> · last check {check.likes?.toLocaleString()} likes, {(check.comments ?? 0).toLocaleString()} comments ({rate} likes per view)</>;
}
