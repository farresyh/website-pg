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
import { ImageUrlInput } from "@/components/gallery/ImageUrlInput";
import type { HeroSlide, SaveHeroSlideValues } from "@/lib/hero-slides";
import { isoToKlInput, klInputToIso } from "@/lib/date-range";
import { Textarea } from "@/components/ui/textarea";

interface HeroSlideModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSubmit: (values: SaveHeroSlideValues) => Promise<void>;
  onDelete?: () => Promise<void>;
  /** null = create mode (no delete action, sort_order defaults to end of list). */
  slide: HeroSlide | null;
  nextSortOrder: number;
}


/** RM string (what admin types) <-> integer sen (what the backend stores, ORD-9 convention). */
function rmToSen(rm: string): number | null {
  if (!rm.trim()) return null;
  const parsed = Math.round(parseFloat(rm) * 100);
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : null;
}
function senToRm(sen: number | null): string {
  return sen != null ? (sen / 100).toFixed(2) : "";
}

function HeroSlideFields({
  onClose,
  onSubmit,
  onDelete,
  slide,
  nextSortOrder,
}: Omit<HeroSlideModalProps, "isOpen">) {
  const [eyebrow, setEyebrow] = useState(slide?.eyebrow ?? "");
  const [title, setTitle] = useState(slide?.title ?? "");
  const [description, setDescription] = useState(slide?.description ?? "");
  const [imageUrl, setImageUrl] = useState(slide?.image_url ?? "");
  const [priceFromRm, setPriceFromRm] = useState(senToRm(slide?.price_from_sen ?? null));
  const [primaryCtaLabel, setPrimaryCtaLabel] = useState(slide?.primary_cta_label ?? "");
  const [primaryCtaHref, setPrimaryCtaHref] = useState(slide?.primary_cta_href ?? "");
  const [secondaryCtaLabel, setSecondaryCtaLabel] = useState(slide?.secondary_cta_label ?? "");
  const [secondaryCtaHref, setSecondaryCtaHref] = useState(slide?.secondary_cta_href ?? "");
  const [isActive, setIsActive] = useState(slide?.is_active ?? true);
  const [sortOrder, setSortOrder] = useState(String(slide?.sort_order ?? nextSortOrder));
  const [startsAt, setStartsAt] = useState(isoToKlInput(slide?.starts_at ?? null));
  const [endsAt, setEndsAt] = useState(isoToKlInput(slide?.ends_at ?? null));

  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [confirmingDelete, setConfirmingDelete] = useState(false);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      await onSubmit({
        eyebrow: eyebrow || null,
        title: title || null,
        description: description || null,
        image_url: imageUrl || null,
        price_from_sen: rmToSen(priceFromRm),
        primary_cta_label: primaryCtaLabel || null,
        primary_cta_href: primaryCtaHref || null,
        secondary_cta_label: secondaryCtaLabel || null,
        secondary_cta_href: secondaryCtaHref || null,
        is_active: isActive,
        sort_order: parseInt(sortOrder, 10) || 0,
        starts_at: klInputToIso(startsAt),
        ends_at: klInputToIso(endsAt),
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  async function handleDelete() {
    if (!onDelete) return;
    setError(null);
    setSubmitting(true);
    try {
      await onDelete();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
      setSubmitting(false);
    }
  }

  return (
    <>
      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {error}
        </p>
      )}

      {confirmingDelete ? (
        <div className="space-y-4">
          <p className="text-sm text-ink">
            Delete <span className="font-medium">{slide?.title || "this asset-only slide"}</span>? This cannot be undone.
          </p>
          <div className="flex items-center justify-end gap-3">
            <Button type="button" variant="outlined" onClick={() => setConfirmingDelete(false)} disabled={submitting}>
              Cancel
            </Button>
            <Button type="button" severity="danger" onClick={handleDelete} disabled={submitting}>
              {submitting ? "Deleting…" : "Delete Slide"}
            </Button>
          </div>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <Label htmlFor="slide_eyebrow">Eyebrow (optional)</Label>
            <Input id="slide_eyebrow" value={eyebrow} onChange={(e) => setEyebrow(e.target.value)} placeholder="e.g. Limited Offer" />
          </div>
          <div>
            <Label htmlFor="slide_title">Title (optional)</Label>
            <Input id="slide_title" value={title} onChange={(e) => setTitle(e.target.value)} />
            <p className="mt-1.5 text-xs text-ink-muted">
              Leave blank for an asset-only banner (all copy baked into the image) — an image or a title is required, not both.
            </p>
          </div>
          <div>
            <Label htmlFor="slide_description">Description (optional)</Label>
            <Textarea
              id="slide_description"
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              rows={3}
            />
          </div>
          <div>
            <Label htmlFor="slide_image_url">Image URL (optional)</Label>
            <ImageUrlInput id="slide_image_url" value={imageUrl} onChange={setImageUrl} placeholder="Paste a hosted image URL" />
            <p className="mt-1.5 text-xs text-ink-muted">
              Recommended 1600×800px (2:1) — the hero slider displays at exactly this ratio on every screen size,
              so an off-ratio image gets cropped to fit. No banner falls back to the storefront&apos;s default gradient treatment.
            </p>
          </div>
          <div>
            <Label htmlFor="slide_price_from">&quot;Starting at RM&quot; (optional display copy)</Label>
            <Input
              id="slide_price_from"
              type="number"
              step="0.01"
              min="0"
              value={priceFromRm}
              onChange={(e) => setPriceFromRm(e.target.value)}
              placeholder="e.g. 4.00"
            />
            <p className="mt-1.5 text-xs text-ink-muted">
              Marketing copy only — not linked to any real package price.
            </p>
          </div>

          <div className="grid grid-cols-2 gap-4 border-t border-border pt-4">
            <p className="col-span-2 -mt-1 text-xs text-ink-muted">
              Both optional, but fill both or neither — a label with no link (or a link with no label) is rejected.
            </p>
            <div>
              <Label htmlFor="slide_primary_cta_label">Primary button label (optional)</Label>
              <Input id="slide_primary_cta_label" value={primaryCtaLabel} onChange={(e) => setPrimaryCtaLabel(e.target.value)} />
            </div>
            <div>
              <Label htmlFor="slide_primary_cta_href">Primary button link (optional)</Label>
              <Input id="slide_primary_cta_href" value={primaryCtaHref} onChange={(e) => setPrimaryCtaHref(e.target.value)} placeholder="/order/free-fire" />
            </div>
            <div>
              <Label htmlFor="slide_secondary_cta_label">Secondary button label (optional)</Label>
              <Input id="slide_secondary_cta_label" value={secondaryCtaLabel} onChange={(e) => setSecondaryCtaLabel(e.target.value)} />
            </div>
            <div>
              <Label htmlFor="slide_secondary_cta_href">Secondary button link (optional)</Label>
              <Input id="slide_secondary_cta_href" value={secondaryCtaHref} onChange={(e) => setSecondaryCtaHref(e.target.value)} />
            </div>
          </div>

          <div className="grid grid-cols-2 gap-4 border-t border-border pt-4">
            <div>
              <Label htmlFor="slide_sort_order">Sort order</Label>
              <Input
                id="slide_sort_order"
                type="number"
                min="0"
                value={sortOrder}
                onChange={(e) => setSortOrder(e.target.value)}
              />
            </div>
            <label className="flex items-center gap-2 self-end pb-2.5 text-sm text-ink">
              <input type="checkbox" className="accent-cyan-600" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} />
              Active
            </label>
            <div>
              <Label htmlFor="slide_starts_at">Starts at, Malaysia time (optional)</Label>
              <Input
                id="slide_starts_at"
                type="datetime-local"
                value={startsAt}
                onChange={(e) => setStartsAt(e.target.value)}
              />
            </div>
            <div>
              <Label htmlFor="slide_ends_at">Ends at, Malaysia time (optional)</Label>
              <Input
                id="slide_ends_at"
                type="datetime-local"
                value={endsAt}
                onChange={(e) => setEndsAt(e.target.value)}
              />
            </div>
          </div>

          <div className="flex items-center justify-between pt-2">
            {slide && onDelete ? (
              <Button type="button" severity="danger" onClick={() => setConfirmingDelete(true)} disabled={submitting}>
                Delete Slide
              </Button>
            ) : (
              <span />
            )}
            <div className="flex gap-3">
              <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
                Cancel
              </Button>
              <Button type="submit" disabled={submitting}>
                {submitting ? "Saving…" : "Save"}
              </Button>
            </div>
          </div>
        </form>
      )}
    </>
  );
}

export default function HeroSlideModal({ isOpen, onClose, onSubmit, onDelete, slide, nextSortOrder }: HeroSlideModalProps) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-lg">
            <DialogHeader>
              <DialogTitle>{slide ? "Edit Hero Slide" : "Add Hero Slide"}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && (
                <HeroSlideFields onClose={onClose} onSubmit={onSubmit} onDelete={onDelete} slide={slide} nextSortOrder={nextSortOrder} />
              )}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
