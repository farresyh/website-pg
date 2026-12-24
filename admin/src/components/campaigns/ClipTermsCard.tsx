"use client";

/**
 * ADR-148 PR 3 (decisions 24, 25, 27; S22; B5): the campaign's PekanClip terms. Clippers see
 * only the title, KOL name, cover, brief, hashtags, platforms, rate and budget left (T19), never
 * the KOL fee or sales on the rest of this page. Opening needs the KOL's written OK on file.
 */

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Tag } from "@/components/ui/tag";
import { Textarea } from "@/components/ui/textarea";
import { notify } from "@/components/ui/toast";
import { ReportCard } from "@/components/reports/ReportKit";
import { ApiError } from "@/lib/api-client";
import { rm, toSen } from "@/lib/campaigns";
import {
  PLATFORM_LABEL,
  downloadKolOk,
  getClipTerms,
  saveClipTerms,
  uploadKolOk,
  type ClipPlatform,
  type ClipTermsPayload,
} from "@/lib/clip-terms";

type Form = {
  title: string;
  kol_name: string;
  cover_image_url: string;
  brief: string;
  must_include: string;
  source_links: string;
  hashtags: string;
  platforms: ClipPlatform[];
  budget: string;
  rate: string;
  minViews: string;
  maxPerClip: string;
  is_open: boolean;
};

const rmInput = (sen: number) => (sen / 100).toFixed(2);

function toForm(data: ClipTermsPayload, campaignName: string): Form {
  const t = data.terms;
  return {
    title: t?.title ?? "",
    kol_name: t?.kol_name ?? campaignName,
    cover_image_url: t?.cover_image_url ?? "",
    brief: t?.brief ?? "",
    must_include: t?.must_include ?? "",
    source_links: (t?.source_links ?? []).join("\n"),
    hashtags: (t?.hashtags ?? data.defaults.hashtags).join(" "),
    platforms: t?.platforms ?? data.defaults.platforms,
    budget: rmInput(t?.budget_sen ?? data.defaults.budget_sen),
    rate: rmInput(t?.rate_per_1k_sen ?? data.defaults.rate_per_1k_sen),
    minViews: String(t?.min_views ?? data.defaults.min_views),
    maxPerClip: rmInput(t?.max_per_clip_sen ?? data.defaults.max_per_clip_sen),
    is_open: t?.is_open ?? false,
  };
}

const todayKl = () => new Date().toLocaleDateString("en-CA", { timeZone: "Asia/Kuala_Lumpur" });

export default function ClipTermsCard({ campaignId, campaignName }: { campaignId: number; campaignName: string }) {
  const [data, setData] = useState<ClipTermsPayload | null>(null);
  const [form, setForm] = useState<Form | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [okFile, setOkFile] = useState<File | null>(null);
  const [okOn, setOkOn] = useState(todayKl());

  const apply = useCallback((d: ClipTermsPayload) => {
    setData(d);
    setForm(toForm(d, campaignName));
  }, [campaignName]);

  useEffect(() => {
    getClipTerms(campaignId).then(apply, (err) => setError(err instanceof ApiError ? err.message : "Could not load the clip terms."));
  }, [campaignId, apply]);

  if (!data || !form) {
    return <ReportCard title="PekanClip">{error ? <p className="text-sm text-danger-ink">{error}</p> : <p className="text-sm text-ink-muted">Loading…</p>}</ReportCard>;
  }

  const set = <K extends keyof Form>(key: K, value: Form[K]) => setForm({ ...form, [key]: value });
  const togglePlatform = (p: ClipPlatform) =>
    set("platforms", form.platforms.includes(p) ? form.platforms.filter((x) => x !== p) : [...form.platforms, p]);

  async function save(e: React.FormEvent) {
    e.preventDefault();
    if (!form) return;
    setBusy(true);
    setError(null);
    try {
      apply(
        await saveClipTerms(campaignId, {
          title: form.title.trim(),
          kol_name: form.kol_name.trim(),
          cover_image_url: form.cover_image_url.trim() || null,
          brief: form.brief,
          must_include: form.must_include.trim() || null,
          source_links: form.source_links.split("\n").map((l) => l.trim()).filter(Boolean),
          hashtags: form.hashtags.split(/[\s,]+/).map((h) => h.trim()).filter(Boolean),
          platforms: form.platforms,
          budget_sen: toSen(form.budget) ?? -1,
          rate_per_1k_sen: toSen(form.rate) ?? -1,
          min_views: /^\d[\d,]*$/.test(form.minViews.trim()) ? Number(form.minViews.replaceAll(",", "")) : -1,
          max_per_clip_sen: toSen(form.maxPerClip) ?? -1,
          is_open: form.is_open,
        }),
      );
      notify.success("Clip terms saved");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not save the clip terms.");
    } finally {
      setBusy(false);
    }
  }

  async function addOk(e: React.FormEvent) {
    e.preventDefault();
    if (!okFile) return;
    setBusy(true);
    setError(null);
    try {
      await uploadKolOk(campaignId, okFile, okOn);
      setOkFile(null);
      // Only the file list: the form may hold unsaved edits.
      setData(await getClipTerms(campaignId));
      notify.success("KOL OK uploaded");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not upload the file.");
    } finally {
      setBusy(false);
    }
  }

  const terms = data.terms;
  const [minRate, maxRate] = data.rate_range_sen;
  const status = data.accepting_clips
    ? <Tag severity="success">Taking clips</Tag>
    : terms?.is_open && data.campaign_ended
      ? <Tag severity="warn">Open, but the campaign has ended</Tag>
      : terms?.is_open
        ? <Tag severity="warn">Budget full</Tag>
        : <Tag severity="secondary">{terms ? "Closed" : "Not set up"}</Tag>;

  return (
    <ReportCard
      title="PekanClip"
      subtitle="Clippers clip this KOL's content and earn per 1,000 verified views from this budget. Clippers never see the KOL fee or sales."
      actions={status}
    >
      <div className="space-y-6">
        <section>
          <h3 className="text-sm font-semibold text-ink">KOL&apos;s written OK</h3>
          <p className="mt-1 text-theme-xs text-ink-muted">A screenshot or PDF of the KOL agreeing to clips of their content. Required before opening; a new file keeps the old ones.</p>
          {data.kol_oks.length > 0 && (
            <ul className="mt-2 space-y-1 text-sm">
              {data.kol_oks.map((ok, i) => (
                <li key={ok.id} className="flex flex-wrap items-center gap-2">
                  <button type="button" className="text-cyan-ink hover:underline" onClick={() => downloadKolOk(campaignId, ok)}>{ok.original_name}</button>
                  <span className="text-ink-muted">OK given {ok.ok_on}{ok.uploaded_by ? ` · uploaded by ${ok.uploaded_by}` : ""}</span>
                  {i === 0 && <Tag severity="info">In force</Tag>}
                </li>
              ))}
            </ul>
          )}
          <form onSubmit={addOk} className="mt-3 flex flex-wrap items-end gap-3">
            <div>
              <Label htmlFor="ct-ok-file">File (JPG, PNG or PDF, up to 5 MB)</Label>
              <Input id="ct-ok-file" type="file" accept=".jpg,.jpeg,.png,.pdf" onChange={(e) => setOkFile(e.target.files?.[0] ?? null)} />
            </div>
            <div>
              <Label htmlFor="ct-ok-on">Date the KOL gave the OK</Label>
              <Input id="ct-ok-on" type="date" max={todayKl()} value={okOn} onChange={(e) => setOkOn(e.target.value)} required />
            </div>
            <Button type="submit" variant="outlined" disabled={busy || !okFile}>Upload</Button>
          </form>
        </section>

        <form onSubmit={save} className="grid grid-cols-1 gap-4 md:grid-cols-2">
          <div>
            <Label htmlFor="ct-title">Title clippers see</Label>
            <Input id="ct-title" value={form.title} maxLength={120} onChange={(e) => set("title", e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="ct-kol">KOL name clippers see</Label>
            <Input id="ct-kol" value={form.kol_name} maxLength={80} onChange={(e) => set("kol_name", e.target.value)} required />
          </div>
          <div className="md:col-span-2">
            <Label htmlFor="ct-cover">Cover image URL (from the Gallery, optional)</Label>
            <Input id="ct-cover" type="url" value={form.cover_image_url} onChange={(e) => set("cover_image_url", e.target.value)} placeholder="https://…" aria-describedby="ct-cover-hint" />
            <p id="ct-cover-hint" className="mt-1 text-xs text-ink-muted">
              Landscape 4:3, 1200 × 900 px (JPG, PNG or WebP). Every PekanClip cover box is 4:3 and crops to fill, so keep faces and text away from the edges. Use a Gallery link (cdn.pekangame.space): the PekanClip site blocks images from other hosts.
            </p>
          </div>
          <div className="md:col-span-2">
            <Label htmlFor="ct-brief">Brief: what to clip (public)</Label>
            <Textarea id="ct-brief" value={form.brief} maxLength={5000} onChange={(e) => set("brief", e.target.value)} required />
          </div>
          <div className="md:col-span-2">
            <Label htmlFor="ct-must">Must include (optional, one per line, public)</Label>
            <Textarea id="ct-must" value={form.must_include} maxLength={2000} onChange={(e) => set("must_include", e.target.value)} />
          </div>
          <div className="md:col-span-2">
            <Label htmlFor="ct-links">Source footage links (one per line, up to 10)</Label>
            <Textarea id="ct-links" value={form.source_links} onChange={(e) => set("source_links", e.target.value)} placeholder="https://youtu.be/…" aria-describedby="ct-links-hint" />
            <p id="ct-links-hint" className="mt-1 text-xs text-ink-muted">Only signed-in clippers see these. The brief and “Must include” are on the public campaign page, so keep links here.</p>
          </div>
          <div>
            <Label htmlFor="ct-hashtag">Required hashtags (up to 3, space between)</Label>
            <Input id="ct-hashtag" value={form.hashtags} maxLength={160} onChange={(e) => set("hashtags", e.target.value)} required />
          </div>
          <fieldset>
            <legend className="mb-1.5 text-sm font-medium text-ink">Platforms</legend>
            <div className="flex gap-4 pt-2">
              {(Object.keys(PLATFORM_LABEL) as ClipPlatform[]).map((p) => (
                <label key={p} className="flex items-center gap-2 text-sm text-ink">
                  <input type="checkbox" checked={form.platforms.includes(p)} onChange={() => togglePlatform(p)} />
                  {PLATFORM_LABEL[p]}
                </label>
              ))}
            </div>
          </fieldset>
          <div>
            <Label htmlFor="ct-budget">Clip budget for the whole campaign (RM)</Label>
            <Input id="ct-budget" inputMode="decimal" value={form.budget} onChange={(e) => set("budget", e.target.value)} required />
            <p className="mt-1 text-theme-xs text-ink-muted">
              Used {rm(terms?.used_sen ?? 0)}. It can be raised any time, never below what is used. When it is spent, it is spent.
            </p>
          </div>
          <div>
            <Label htmlFor="ct-rate">Rate per 1,000 views (RM)</Label>
            <Input id="ct-rate" inputMode="decimal" value={form.rate} onChange={(e) => set("rate", e.target.value)} required />
            <p className="mt-1 text-theme-xs text-ink-muted">
              {rm(minRate)} to {rm(maxRate)}. A change applies only to clips that enter after it.
            </p>
          </div>
          <div>
            <Label htmlFor="ct-min-views">Minimum views per clip</Label>
            <Input id="ct-min-views" inputMode="numeric" value={form.minViews} onChange={(e) => set("minViews", e.target.value)} required />
            <p className="mt-1 text-theme-xs text-ink-muted">
              A clip below it earns nothing; once it is reached, every view is paid from the first. 0 = no minimum. A change applies only to clips that enter after it.
            </p>
          </div>
          <div>
            <Label htmlFor="ct-max-clip">Most one clip can earn (RM)</Label>
            <Input id="ct-max-clip" inputMode="decimal" value={form.maxPerClip} onChange={(e) => set("maxPerClip", e.target.value)} required />
            <p className="mt-1 text-theme-xs text-ink-muted">Views past it are free. 0 = no cap. A change applies only to clips that enter after it.</p>
          </div>
          <div className="flex items-center gap-3 md:col-span-2">
            <Switch checked={form.is_open} onChange={(v) => set("is_open", v)} ariaLabel="Open for clips" />
            <span className="text-sm text-ink">Open for clips</span>
          </div>
          {error && <p className="text-sm text-danger-ink md:col-span-2">{error}</p>}
          <div className="md:col-span-2">
            <Button type="submit" disabled={busy}>{busy ? "Saving…" : terms ? "Save clip terms" : "Set up clip terms"}</Button>
          </div>
        </form>
      </div>
    </ReportCard>
  );
}
