"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { CampaignStatusBadge, ClipLimits, ClipList, ClipRow } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Button, buttonClass, Card, EmptyState, Eyebrow, Loading, Mono, Notice, RateBadge, rm, BudgetBar, views } from "@/components/clip/kit";
import { SubmitClipForm } from "@/components/clip/SubmitClipForm";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { ClipApiError, getCampaign, type CampaignDetail, type ClipRowData } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";
import { clipWorthSen } from "@/lib/clip/money";

/**
 * ADR-148 F2, F5, G1, G5 (FigCraft v2 "04 Campaign details"): no Join. Facts, the budget bar, the
 * required-hashtags banner with Copy, the brief, how you earn, and the inline submit form with
 * "Your clips here". On mobile a sticky bar replaces the bottom nav.
 */
export default function ClipCampaignPage() {
  const { t } = useClip();
  const c = t.site.campaign;
  const params = useParams<{ id: string }>();
  const session = useClipSession();
  const rules = useClipRules();
  const [data, setData] = useState<{ campaign: CampaignDetail; your_clips: ClipRowData[] } | null>(null);
  const [state, setState] = useState<"loading" | "missing" | "failed" | "ok">("loading");
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    if (!session) return;
    (async () => {
      try {
        setData(await getCampaign(session.token, Number(params.id)));
        setState("ok");
      } catch (err) {
        setState(err instanceof ClipApiError && err.status === 404 ? "missing" : "failed");
      }
    })();
  }, [session, params.id]);

  if (state === "missing") return <Notice tone="danger">{c.notFound}</Notice>;
  if (state === "failed") return <Notice tone="danger">{t.common.networkError}</Notice>;
  if (!data || !session) return <Loading label={t.common.loading} />;

  const { campaign } = data;
  const tags = campaign.hashtags.join(" ");
  const days = rules?.tracking_days ?? 30;
  const toForm = () => document.getElementById("submit")?.scrollIntoView({ behavior: "smooth" });

  async function copy() {
    await navigator.clipboard?.writeText(tags).catch(() => null);
    setCopied(true);
    setTimeout(() => setCopied(false), 1500);
  }

  const facts: [string, React.ReactNode][] = [
    [c.rate, `${rm(campaign.rate_per_1k_sen)} / ${t.site.campaigns.per}`],
    [c.counted, fill(c.countedValue, { days })],
    [c.platforms, campaign.platforms.map((p) => (p === "youtube" ? "Shorts" : "TikTok")).join(" · ")],
    [c.total, rm(campaign.budget_sen)],
    [c.left, rm(campaign.budget_left_sen)],
    ...(campaign.min_views > 0 ? [[c.minViews, fill(c.minViewsValue, { n: views(campaign.min_views) })] as [string, string]] : []),
    ...(campaign.max_per_clip_sen > 0 ? [[c.maxPerClip, rm(campaign.max_per_clip_sen)] as [string, string]] : []),
    [c.yours, String(campaign.your_clips ?? 0)],
  ];

  return (
    <div className="space-y-8 pb-16 lg:pb-0">
      <Link href="/campaigns" className="block w-fit text-sm font-semibold text-pc-primary hover:underline">
        ← {c.back}
      </Link>

      <div className="grid gap-6 md:grid-cols-[360px_minmax(0,1fr)]">
        <div className="relative aspect-[4/3] w-full overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-on-fixed shadow-pc-4 md:max-w-[360px]">
          {campaign.cover_image_url && (
            // eslint-disable-next-line @next/next/no-img-element -- an admin-set cover URL
            <img src={campaign.cover_image_url} alt="" className="absolute inset-0 size-full object-cover" />
          )}
        </div>
        <div className="min-w-0 space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <CampaignStatusBadge status={campaign.status} />
            <RateBadge sen={campaign.rate_per_1k_sen} per={t.site.campaigns.per} />
          </div>
          <h1 className="font-pc-display text-[28px] font-bold leading-tight tracking-[-0.02em] md:text-[40px]">{campaign.title}</h1>
          <p className="font-semibold">{campaign.kol_name}</p>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
            {facts.map(([label, value]) => (
              <div key={label} className="rounded-[8px] border-2 border-pc-ink bg-pc-card p-3">
                <Eyebrow>{label}</Eyebrow>
                <Mono className="mt-1 block font-bold">{value}</Mono>
              </div>
            ))}
          </div>
          <BudgetBar usedPercent={campaign.budget_used_percent} leftSen={campaign.budget_left_sen} usedLabel={t.site.campaigns.claimed} leftLabel={t.site.campaigns.left} />
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-[8px] border-2 border-pc-ink bg-pc-warning p-3 pl-4">
            <p className="font-semibold text-pc-ink">{fill(c.required, { tags })}</p>
            <Button onClick={copy}>{copied ? c.copied : c.copy}</Button>
          </div>
          <div className="hidden flex-wrap items-center gap-3 md:flex">
            <Button variant="primary" onClick={toForm} disabled={campaign.status === "budget_full" || campaign.status === "closed"}>
              {t.site.submit.title}
            </Button>
            {campaign.source_links[0] && (
              <a href={campaign.source_links[0]} target="_blank" rel="noopener noreferrer" className={buttonClass("outline")}>
                {c.sources}
              </a>
            )}
            {rules && !rules.platform_fee && <Mono className="text-sm text-pc-muted">{c.noFee}</Mono>}
          </div>
        </div>
      </div>

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_352px]">
        <Card className="p-5 md:p-6">
          <h2 className="font-pc-display text-2xl font-semibold">{c.brief}</h2>
          <p className="mt-4 text-xs font-semibold uppercase tracking-[0.08em] text-pc-teal">{c.whatToClip}</p>
          <p className="mt-2 whitespace-pre-line">{campaign.brief}</p>
          {campaign.must_include && (
            <>
              <p className="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-pc-teal">{c.mustInclude}</p>
              <p className="mt-2 whitespace-pre-line">{campaign.must_include}</p>
            </>
          )}
          {campaign.source_links.length > 1 && (
            <ul className="mt-4 space-y-1 text-sm">
              {campaign.source_links.map((href) => (
                <li key={href}>
                  <a href={href} target="_blank" rel="noopener noreferrer" className="break-all text-pc-primary underline">
                    {href}
                  </a>
                </li>
              ))}
            </ul>
          )}
          <div className="mt-5 rounded-[8px] border-2 border-pc-danger bg-pc-danger-container p-4">
            <p className="text-xs font-semibold uppercase tracking-[0.08em] text-pc-danger">{c.notAllowed}</p>
            <ul className="mt-2 list-disc space-y-1 pl-5 text-sm">
              <li>{c.notAllowed1}</li>
              <li>{c.notAllowed2}</li>
              <li>{fill(c.notAllowed3, { days })}</li>
            </ul>
          </div>
        </Card>
        <Card className="h-fit p-5 md:p-6">
          <h2 className="font-pc-display text-xl font-semibold">{c.howEarn}</h2>
          <div className="mt-3 rounded-[6px] border-2 border-pc-ink bg-pc-container p-3 font-pc-mono text-sm">
            views ÷ 1,000 × {rm(campaign.rate_per_1k_sen)}
            <br />
            <span className="text-pc-muted">{fill(c.example, { amount: rm(clipWorthSen(25000, campaign.rate_per_1k_sen, campaign.min_views, campaign.max_per_clip_sen)) })}</span>
          </div>
          <p className="mt-3 text-sm text-pc-muted">{fill(c.formula, { rate: rm(campaign.rate_per_1k_sen), days })}</p>
          <ClipLimits campaign={campaign} className="mt-3 text-sm font-semibold" />
        </Card>
      </div>

      <div id="submit" className="grid scroll-mt-6 gap-6 lg:grid-cols-[minmax(0,1fr)_352px]">
        <SubmitClipForm
          campaign={campaign}
          token={session.token}
          rules={rules}
          onSubmitted={(clip) => setData((d) => (d ? { ...d, your_clips: [clip, ...d.your_clips] } : d))}
        />
        <Card className="h-fit p-5 md:p-6">
          <h2 className="font-pc-display text-xl font-semibold">{c.yourClipsHere}</h2>
          <div className="mt-4">
            {data.your_clips.length === 0 ? (
              <EmptyState title={c.noClipsTitle} text={c.noClipsText} />
            ) : (
              <ClipList>
                {data.your_clips.map((clip) => (
                  <ClipRow key={clip.id} clip={clip} rules={rules} />
                ))}
              </ClipList>
            )}
          </div>
        </Card>
      </div>

      {/* Mobile sticky bar: the rate and "Submit a clip" (it replaces the bottom nav here). */}
      <div className="fixed inset-x-0 bottom-0 z-20 flex items-center justify-between gap-3 border-t-2 border-pc-ink bg-pc-page p-3 md:hidden">
        <RateBadge sen={campaign.rate_per_1k_sen} per={t.site.campaigns.per} />
        <Button variant="primary" onClick={toForm}>
          {t.site.submit.title}
        </Button>
      </div>
    </div>
  );
}
