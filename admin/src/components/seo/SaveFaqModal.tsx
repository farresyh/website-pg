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
import SharedTextNote from "@/components/seo/SharedTextNote";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import type { Faq, SaveFaqValues } from "@/lib/seo";
import { Textarea } from "@/components/ui/textarea";

interface Props {
  isOpen: boolean;
  faq: Faq | null;
  /** Default position for a new entry — after the current last one. */
  nextSortOrder: number;
  onClose: () => void;
  onSubmit: (values: SaveFaqValues) => Promise<void>;
}

/** Fresh mount per open (see SaveRedirectModal). */
function Fields({ faq, nextSortOrder, onClose, onSubmit }: Omit<Props, "isOpen">) {
  const [question, setQuestion] = useState(faq?.question ?? "");
  const [answer, setAnswer] = useState(faq?.answer ?? "");
  const [sortOrder, setSortOrder] = useState(String(faq?.sort_order ?? nextSortOrder));
  const [isActive, setIsActive] = useState(faq?.is_active ?? true);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      await onSubmit({ question, answer, sort_order: Number(sortOrder), is_active: isActive });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <>
      <p className="mb-5 text-sm text-ink-muted">
        Plain text. <code>{"{store_name}"}</code> becomes each brand&apos;s own store name.
      </p>
      <SharedTextNote className="mb-5" />

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <Label htmlFor="faq_question">Question</Label>
          <Input id="faq_question" maxLength={255} value={question} onChange={(e) => setQuestion(e.target.value)} required />
        </div>
        <div>
          <Label htmlFor="faq_answer">Answer ({answer.length}/2000)</Label>
          <Textarea
            id="faq_answer"
            rows={5}
            maxLength={2000}
            value={answer}
            onChange={(e) => setAnswer(e.target.value)}
            required
          />
        </div>
        <div>
          <Label htmlFor="faq_sort_order">Position (lower shows first)</Label>
          <Input id="faq_sort_order" type="number" min={0} max={65535} value={sortOrder} onChange={(e) => setSortOrder(e.target.value)} required />
        </div>
        <label className="flex items-center gap-2 text-sm text-ink">
          <input type="checkbox" className="accent-cyan-600" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} />
          Shown on the storefront
        </label>

        <div className="flex items-center justify-end gap-3 pt-2">
          <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>Cancel</Button>
          <Button type="submit" disabled={submitting}>{submitting ? "Saving…" : faq ? "Save" : "Add Question"}</Button>
        </div>
      </form>
    </>
  );
}

export default function SaveFaqModal({ isOpen, faq, nextSortOrder, onClose, onSubmit }: Props) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-lg">
            <DialogHeader>
              <DialogTitle>{faq ? "Edit Question" : "Add Question"}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && <Fields faq={faq} nextSortOrder={nextSortOrder} onClose={onClose} onSubmit={onSubmit} />}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
