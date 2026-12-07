"use client";

import React, { useState } from "react";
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
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import type { CrawlerRule, SaveCrawlerRuleValues } from "@/lib/seo";
import { Textarea } from "@/components/ui/textarea";

interface Props {
  isOpen: boolean;
  rule: CrawlerRule | null;
  onClose: () => void;
  onSubmit: (values: SaveCrawlerRuleValues) => Promise<void>;
}

/** Renders as a child of <Modal>, which unmounts while closed — same fresh-mount-per-open reasoning as CreateBlacklistEntryModal. */
function Fields({ rule, onClose, onSubmit }: Omit<Props, "isOpen">) {
  const [botName, setBotName] = useState(rule?.bot_name ?? "");
  const [userAgent, setUserAgent] = useState(rule?.user_agent ?? "");
  const [isAllowed, setIsAllowed] = useState(rule?.is_allowed ?? true);
  const [crawlDelay, setCrawlDelay] = useState(rule?.crawl_delay?.toString() ?? "");
  const [disallowPaths, setDisallowPaths] = useState((rule?.disallow_paths ?? []).join("\n"));
  const [sortOrder, setSortOrder] = useState(String(rule?.sort_order ?? 0));
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      await onSubmit({
        bot_name: botName,
        user_agent: userAgent,
        is_allowed: isAllowed,
        crawl_delay: crawlDelay ? Number(crawlDelay) : null,
        disallow_paths: disallowPaths.split("\n").map((p) => p.trim()).filter(Boolean),
        sort_order: Number(sortOrder),
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <>
      <p className="mb-5 text-sm text-ink-muted">Feeds the storefront&apos;s /robots.txt via app/robots.ts.</p>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <Label htmlFor="bot_name">Bot name</Label>
          <Input id="bot_name" placeholder="GPTBot" value={botName} onChange={(e) => setBotName(e.target.value)} required />
        </div>
        <div>
          <Label htmlFor="user_agent">User-agent token</Label>
          <Input id="user_agent" placeholder="GPTBot" value={userAgent} onChange={(e) => setUserAgent(e.target.value)} required />
        </div>
        <label className="flex items-center gap-2 text-sm text-ink">
          <input type="checkbox" className="accent-cyan-600" checked={isAllowed} onChange={(e) => setIsAllowed(e.target.checked)} />
          Allowed to crawl
        </label>
        <div>
          <Label htmlFor="crawl_delay">Crawl delay (seconds, optional)</Label>
          <Input
            id="crawl_delay"
            type="number"
            value={crawlDelay}
            onChange={(e) => setCrawlDelay(e.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="disallow_paths">Disallow paths (one per line)</Label>
          <Textarea
            id="disallow_paths"
            rows={3}
            value={disallowPaths}
            onChange={(e) => setDisallowPaths(e.target.value)}
            placeholder="/admin&#10;/checkout"
            className="font-mono"
          />
        </div>
        <div>
          <Label htmlFor="sort_order">Sort order</Label>
          <Input
            id="sort_order"
            type="number"
            value={sortOrder}
            onChange={(e) => setSortOrder(e.target.value)}
          />
        </div>

        <div className="flex items-center justify-end gap-3 pt-2">
          <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>Cancel</Button>
          <Button type="submit" disabled={submitting}>{submitting ? "Saving…" : rule ? "Save" : "Add Rule"}</Button>
        </div>
      </form>
    </>
  );
}

export default function SaveCrawlerRuleModal({ isOpen, rule, onClose, onSubmit }: Props) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-md">
            <DialogHeader>
              <DialogTitle>{rule ? "Edit Bot Rule" : "Add Custom Rule"}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && <Fields rule={rule} onClose={onClose} onSubmit={onSubmit} />}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
