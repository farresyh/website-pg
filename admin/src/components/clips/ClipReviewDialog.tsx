"use client";

/**
 * ADR-148 decisions 11, 12: approve or reject one clip, with the evidence. Approve needs the
 * platform's disclosure label seen on the clip; reject needs a reason the clipper is emailed.
 */

import { useState } from "react";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogHeaderActions,
  DialogClose,
  DialogTitle,
  DialogContent,
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { decideClip, type ClipQueueItem } from "@/lib/clips";

type Props = { item: ClipQueueItem | null; decision: "approve" | "reject"; onClose: () => void; onDone: () => void };

const LABEL_NAME: Record<ClipQueueItem["platform"], string> = {
  tiktok: "“Promotional content” or “Paid partnership”",
  youtube: "“Includes paid promotion”",
};

function Fields({ item, decision, onClose, onDone }: Props & { item: ClipQueueItem }) {
  const [labelSeen, setLabelSeen] = useState(false);
  const [reason, setReason] = useState("");
  const [screenshot, setScreenshot] = useState<File | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const approve = decision === "approve";
  const ready = approve ? labelSeen : reason.trim() !== "";

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    try {
      await decideClip(item.clip_id, { decision, reject_reason: reason.trim(), disclosure_label_seen: labelSeen, screenshot });
      notify.success(approve ? "Clip approved" : "Clip rejected", `${item.clipper.display_name} is emailed.`);
      onDone();
    } catch (err) {
      notify.error("Not saved", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <form onSubmit={submit} className="space-y-4 text-sm">
      <p className="text-ink-muted">
        {item.clipper.display_name} · {item.campaign.title ?? "—"}
      </p>
      <label className="flex items-start gap-2">
        <input type="checkbox" className="mt-1" checked={labelSeen} onChange={(e) => setLabelSeen(e.target.checked)} />
        <span>
          I opened the clip and saw the {LABEL_NAME[item.platform]} label on it.
          {approve && <span className="block text-theme-xs text-ink-subtle">Required to approve.</span>}
        </span>
      </label>
      {!approve && (
        <div>
          <Label htmlFor="reject-reason">Reason (the clipper sees this)</Label>
          <Textarea id="reject-reason" value={reason} maxLength={500} rows={3} onChange={(e) => setReason(e.target.value)} placeholder="For example: the disclosure label is off." />
        </div>
      )}
      <div>
        <Label htmlFor="review-screenshot">Screenshot (optional)</Label>
        <input id="review-screenshot" type="file" accept="image/png,image/jpeg,image/webp" onChange={(e) => setScreenshot(e.target.files?.[0] ?? null)} className="block w-full text-sm text-ink-muted" />
      </div>
      <div className="flex items-center justify-end gap-3 pt-2">
        <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>Cancel</Button>
        <Button type="submit" severity={approve ? undefined : "danger"} disabled={submitting || !ready}>
          {submitting ? "Saving…" : approve ? "Approve" : "Reject"}
        </Button>
      </div>
    </form>
  );
}

export default function ClipReviewDialog(props: Props) {
  const { item, decision, onClose } = props;
  return (
    <Dialog open={item !== null} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-lg">
            <DialogHeader>
              <DialogTitle>{decision === "approve" ? "Approve clip" : "Reject clip"}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>{item && <Fields {...props} item={item} />}</DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
