"use client";

/**
 * docs/prd.md §14/§15 backlog: "Hero Banner / Campaign management" —
 * admin CRUD for the storefront homepage's rotating hero banner.
 * Deliberately separate from a future Promotions feature (founder
 * decision, 2026-07-26) — see lib/hero-slides.ts's doc comment.
 */

import React, { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import PageHeader from "@/components/common/PageHeader";
import { StatusText } from "@/components/orders/StatusText";
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type HeroSlide,
  type SaveHeroSlideValues,
  listHeroSlides,
  createHeroSlide,
  updateHeroSlide,
  updateHeroSlideStatus,
  deleteHeroSlide,
} from "@/lib/hero-slides";
import SlidePicture from "@/components/hero-slides/SlidePicture";
import HeroSlideModal from "@/components/hero-slides/HeroSlideModal";
import { Switch } from "@/components/ui/switch";
import { formatDateTime } from "@/lib/datetime";
import { heroSlideState } from "@/lib/hero-slide-state";

export default function HeroSlidesPage() {
  const router = useRouter();
  const session = useClientSession();

  const [creating, setCreating] = useState(false);
  const [editingSlide, setEditingSlide] = useState<HeroSlide | null>(null);

  const list = useListQuery(session ? "hero-slides" : null, listHeroSlides);
  const slides = list.data;
  const listError = listErrorMessage(list.error, "Could not load the banners.");
  const refresh = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleCreateSubmit(values: SaveHeroSlideValues) {
    if (!session) return;
    await createHeroSlide(values);
    notify.success("Banner created");
    setCreating(false);
    refresh();
  }

  async function handleEditSubmit(values: SaveHeroSlideValues) {
    if (!session || !editingSlide) return;
    await updateHeroSlide(editingSlide.id, values);
    notify.success("Banner updated");
    setEditingSlide(null);
    refresh();
  }

  async function handleDelete() {
    if (!session || !editingSlide) return;
    await deleteHeroSlide(editingSlide.id);
    notify.success("Banner deleted");
    setEditingSlide(null);
    refresh();
  }

  async function handleToggleStatus(slide: HeroSlide) {
    if (!session) return;
    try {
      await updateHeroSlideStatus(slide.id, !slide.is_active);
      notify.success(slide.is_active ? "Banner hidden" : "Banner shown");
      list.mutate((prev) => prev.map((s) => (s.id === slide.id ? { ...s, is_active: !s.is_active } : s)));
    } catch (err) {
      notify.error("Could not update status", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  const nextSortOrder = slides && slides.length > 0 ? Math.max(...slides.map((s) => s.sort_order)) + 1 : 0;

  return (
    <div>
      <PageHeader
        title="Hero Banner"
        description="The rotating banner on the PekanGame home page. A storefront with no live banner of its own shows these too. Other brands set theirs in their own partner portal, under Storefront."
        updatedAt={list.updatedAt}
        onRefresh={list.reload}
      >
        <Button size="small" onClick={() => setCreating(true)}>
          <PlusIcon />
          Add banner
        </Button>
      </PageHeader>

      {listError && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {listError}
        </p>
      )}

      <CardTable
        loading={list.loading}
        empty={listError ? undefined : "No banners yet. Add one to fill the home page banner."}
        headers={["Banner", "Order", "Schedule", "Status", "Show", "Actions"]}
        rows={slides ?? []}
        cells={(slide) => {
          const name = slide.title || "Picture-only banner";
          const state = heroSlideState(slide, list.updatedAt ?? new Date(0));

          return [
            [
              TD_STRONG,
              <div key="banner" className="flex items-center gap-4">
                <SlidePicture key={slide.image_url} src={slide.image_url} className="w-28 shrink-0 sm:w-40" />
                <div className="min-w-32">
                  {name}
                  {slide.eyebrow && <p className="text-theme-xs font-normal text-ink-muted">{slide.eyebrow}</p>}
                  {slide.primary_cta_href && <p className="break-all text-theme-xs font-normal text-ink-muted">Opens {slide.primary_cta_href}</p>}
                </div>
              </div>,
            ],
            [TD, slide.sort_order],
            [
              `${TD} whitespace-nowrap`,
              slide.starts_at || slide.ends_at ? (
                <>
                  {slide.starts_at && <span className="block">From {formatDateTime(slide.starts_at)}</span>}
                  {slide.ends_at && <span className="block">Until {formatDateTime(slide.ends_at)}</span>}
                </>
              ) : (
                "Always on"
              ),
            ],
            ["px-5 py-4", <StatusText key="status" severity={state.severity}>{state.label}</StatusText>],
            ["px-5 py-4", <Switch key="show" ariaLabel={`Show ${name}, order ${slide.sort_order}`} checked={slide.is_active} onChange={() => handleToggleStatus(slide)} />],
            ["px-5 py-4", <Button key="edit" size="small" variant="outlined" onClick={() => setEditingSlide(slide)}>Edit</Button>],
          ];
        }}
      />

      <HeroSlideModal
        isOpen={creating}
        onClose={() => setCreating(false)}
        onSubmit={handleCreateSubmit}
        slide={null}
        nextSortOrder={nextSortOrder}
      />
      <HeroSlideModal
        isOpen={editingSlide !== null}
        onClose={() => setEditingSlide(null)}
        onSubmit={handleEditSubmit}
        onDelete={handleDelete}
        slide={editingSlide}
        nextSortOrder={nextSortOrder}
      />
    </div>
  );
}
