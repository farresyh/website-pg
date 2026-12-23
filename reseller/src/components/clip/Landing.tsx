"use client";

import { useEffect, useState } from "react";
import { CampaignCardTile, CampaignStatusBadge } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Badge, BudgetBar, ButtonLink, Eyebrow, Mono, PlatformChip, RateBadge, rm } from "@/components/clip/kit";
import { getOpenCampaigns, getSignupStatus, type CampaignCard, type ClipRules, type ClipSiteStatus } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";
import { clipWorthSen } from "@/lib/clip/money";
import { ruleVars } from "@/lib/clip/rules";

/**
 * ADR-148 PR 8 follow-up, visual refine (founder, 2026-12-04, from a design review): on the
 * PekanGame palette, fewer competing elements. Violet for the main action and "Get paid", cyan for
 * crop marks, timelines and focus, yellow for warnings only. Hard shadows on the main CTA and the
 * card a section is about; light borders and dividers elsewhere. The layout of open campaigns
 * follows how many there are (one featured, a few in a grid, none as a tidy empty state). Every
 * rule number comes from the server (F8); sample content carries an "Example" tag.
 */
const SECTION = "mx-auto w-full max-w-6xl px-4 sm:px-6";
const H2 = "mt-2 font-pc-display text-[28px] font-bold leading-tight tracking-[-0.02em] sm:text-[36px]";

/** The clip frame's four cyan crop marks (design system: the "clip frame" signature). */
function CropMarks({ inset = "left-3 top-3 right-3 bottom-3" }: { inset?: string }) {
  const [l, tp, r, b] = inset.split(" ");
  return (
    <>
      <span aria-hidden className={`absolute ${l} ${tp} size-5 border-l-[3px] border-t-[3px] border-pc-cyan`} />
      <span aria-hidden className={`absolute ${r} ${tp} size-5 border-r-[3px] border-t-[3px] border-pc-cyan`} />
      <span aria-hidden className={`absolute ${l} ${b} size-5 border-b-[3px] border-l-[3px] border-pc-cyan`} />
      <span aria-hidden className={`absolute ${r} ${b} size-5 border-b-[3px] border-r-[3px] border-pc-cyan`} />
    </>
  );
}

function ExampleTag() {
  const { t } = useClip();
  return <span className="rounded-[4px] border border-dashed border-pc-outline px-1.5 py-0.5 font-pc-mono text-[10px] uppercase tracking-[0.06em] text-pc-muted">{t.landing.example}</span>;
}

/** One dominant clip preview and one supporting frame; the mascot small, at the edge. */
function HeroVisual({ rateSen }: { rateSen: number | null }) {
  const { t } = useClip();
  return (
    <div className="relative mx-auto h-[380px] w-full max-w-[340px] sm:h-[460px] sm:max-w-[420px]">
      <div aria-hidden className="absolute left-0 top-16 h-[250px] w-[150px] -rotate-6 rounded-[8px] border-2 border-pc-ink bg-pc-cyan sm:h-[300px] sm:w-[180px]">
        <CropMarks />
      </div>
      <div className="absolute right-0 top-0 h-[360px] w-[230px] overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-on-fixed shadow-pc-8 sm:h-[440px] sm:w-[280px]">
        <CropMarks inset="left-4 top-4 right-4 bottom-4" />
        <div className="absolute inset-x-6 top-14 flex flex-wrap items-center justify-between gap-2">
          <Badge kind="open">{t.site.campaigns.open}</Badge>
          {rateSen !== null && <RateBadge sen={rateSen} per={t.site.campaigns.per} />}
        </div>
        {/* A clearly labelled placeholder until creator art is cleared with the KOL (decision 13). */}
        <div className="absolute inset-x-6 top-1/2 -translate-y-1/2 text-center">
          <span aria-hidden className="mx-auto grid size-14 place-items-center rounded-full border-2 border-pc-cyan text-xl text-pc-cyan">▶</span>
          <p className="mt-3 font-pc-display text-sm font-semibold text-pc-page">{t.landing.previewLabel}</p>
          <p className="mt-1 font-pc-mono text-[10px] text-pc-page/60">{t.landing.previewNote}</p>
        </div>
        <div aria-hidden className="absolute inset-x-6 bottom-8">
          <div className="h-1.5 overflow-hidden rounded-full bg-pc-page/20">
            <div className="h-full w-2/5 bg-pc-cyan" />
          </div>
          <p className="mt-1.5 font-pc-mono text-[10px] text-pc-page/70">0:12 / 0:32</p>
        </div>
      </div>
      {/* eslint-disable-next-line @next/next/no-img-element -- a small static brand asset */}
      <img src="/images/clip/mascot-phone.webp" alt="" aria-hidden className="absolute -bottom-2 left-6 h-[150px] object-contain sm:h-[180px]" />
    </div>
  );
}

/** One open campaign: a wide featured layout rather than a lone card in a grid. */
function FeaturedCampaign({ campaign }: { campaign: CampaignCard }) {
  const { t } = useClip();
  const s = t.site.campaigns;
  return (
    <article className="mt-8 grid overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-card shadow-pc-4 md:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
      <div className="relative aspect-[4/3] self-start border-b-2 border-pc-ink bg-pc-on-fixed md:border-b-0 md:border-r-2">
        {campaign.cover_image_url && (
          // eslint-disable-next-line @next/next/no-img-element -- an admin-set cover URL (4:3, every cover box is 4:3)
          <img src={campaign.cover_image_url} alt="" className="absolute inset-0 size-full object-cover" />
        )}
        <CropMarks />
        <div className="absolute left-6 top-6">
          <CampaignStatusBadge status={campaign.status} />
        </div>
      </div>
      <div className="flex flex-col gap-4 p-6 md:p-8">
        <p className="text-sm font-semibold text-pc-muted">{campaign.kol_name}</p>
        <h3 className="font-pc-display text-2xl font-bold leading-snug sm:text-3xl">{campaign.title}</h3>
        <div className="flex flex-wrap items-center gap-2">
          <RateBadge sen={campaign.rate_per_1k_sen} per={s.per} />
          {campaign.platforms.map((p) => (
            <PlatformChip key={p} platform={p} />
          ))}
          <Mono className="text-sm text-pc-muted">{campaign.hashtags.join(" ")}</Mono>
        </div>
        <BudgetBar usedPercent={campaign.budget_used_percent} leftSen={campaign.budget_left_sen} usedLabel={s.claimed} leftLabel={s.left} />
        <ButtonLink href={`/campaigns/${campaign.id}`} variant="primary" className="mt-auto self-start">
          {s.viewBrief}
        </ButtonLink>
      </div>
    </article>
  );
}

function Calculator({ rules }: { rules: ClipRules }) {
  const { t, locale } = useClip();
  const [views, setViews] = useState(25000);
  const [rateSen, setRateSen] = useState(rules.default_rate_sen);
  const [clips, setClips] = useState(4);
  const minViews = rules.default_min_views;
  const maxSen = rules.default_max_per_clip_sen;
  const clipSen = clipWorthSen(views, rateSen, minViews, maxSen);
  const limit = views < minViews ? t.landing.calcBelow : maxSen > 0 && clipSen === maxSen ? t.landing.calcCapped : null;
  const vars = ruleVars(rules, locale);

  const slider = (label: string, value: string, input: React.ReactNode) => (
    <label className="block">
      <span className="flex items-center justify-between text-sm font-semibold">
        {label}
        <Mono className="font-bold">{value}</Mono>
      </span>
      {input}
    </label>
  );

  return (
    <div className="grid overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-card shadow-pc-4 lg:grid-cols-[1.4fr_1fr]">
      <div className="space-y-6 p-6">
        {slider(t.landing.calcViews, views.toLocaleString("en-MY"), <input type="range" min={1000} max={200000} step={1000} value={views} onChange={(e) => setViews(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />)}
        {slider(
          t.landing.calcRate,
          rm(rateSen),
          <input type="range" min={rules.rate_min_sen} max={rules.rate_max_sen} step={50} value={rateSen} onChange={(e) => setRateSen(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />,
        )}
        {slider(t.landing.calcClips, String(clips), <input type="range" min={1} max={20} value={clips} onChange={(e) => setClips(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />)}
      </div>
      <div className="flex flex-col justify-between bg-pc-ink p-6 text-pc-page">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.08em] opacity-70">{t.landing.calcMonth}</p>
          <p className="mt-3 font-pc-mono text-[44px] font-bold leading-none text-pc-cyan">{rm(clipSen * clips)}</p>
          <Mono className="mt-3 block text-xs opacity-80">
            {rm(clipSen)} × {clips}
          </Mono>
          {limit && (
            <p role="status" className="mt-3 text-sm font-semibold text-pc-warning">
              {fill(limit, vars)}
            </p>
          )}
        </div>
        <p className="mt-6 text-xs leading-5 opacity-70">{fill(t.landing.calcNote, vars)}</p>
      </div>
    </div>
  );
}

/**
 * SEO/GEO addendum G5: the status comes from the server render, so the first HTML (what search
 * engines, AI engines and link previews read) already carries the figures. Only when the server
 * could not read it does the browser ask again.
 */
export default function Landing({ initialStatus }: { initialStatus: ClipSiteStatus | null }) {
  const { t, locale } = useClip();
  const [status, setStatus] = useState<ClipSiteStatus | null>(initialStatus);
  const [campaigns, setCampaigns] = useState<CampaignCard[] | null>(null);

  useEffect(() => {
    if (initialStatus === null) getSignupStatus().then(setStatus, () => null);
    getOpenCampaigns().then((r) => setCampaigns(r.campaigns), () => setCampaigns([]));
  }, [initialStatus]);

  const rules = status?.rules ?? null;
  const vars = rules ? ruleVars(rules, locale) : null;
  const text = (s: string) => (vars ? fill(s, vars) : s);
  const closed = status?.open === false;
  // G3: after the launch a closed sign-up is a pause, not "opening soon".
  const paused = closed && status?.launched === true;
  const heroRate = campaigns?.[0]?.rate_per_1k_sen ?? rules?.default_rate_sen ?? null;

  return (
    <div>
      {/* Hero */}
      <section className={`${SECTION} grid items-center gap-10 pb-14 pt-10 sm:pt-16 lg:grid-cols-[1.1fr_1fr]`}>
        <div className="space-y-6">
          <Eyebrow className="text-pc-primary">{t.landing.eyebrow}</Eyebrow>
          <h1 className="font-pc-display text-[40px] font-bold leading-[1.04] tracking-[-0.03em] [text-wrap:balance] sm:text-[52px]">
            {t.landing.titleA}
            <br />
            <span className="text-pc-primary">{t.landing.titlePaid}</span> {t.landing.titleRest}
          </h1>
          <p className="max-w-md text-lg leading-7 text-pc-muted">{t.landing.leadShort}</p>
          {/* Sign-up stays off while it is closed: campaigns are the main action then. */}
          <div className="flex flex-wrap items-center gap-3">
            {closed ? (
              <>
                <ButtonLink href="#campaigns" variant="primary">
                  {t.landing.seeCampaigns}
                </ButtonLink>
                <ButtonLink href="/login" variant="text">
                  {t.landing.loginCta}
                </ButtonLink>
              </>
            ) : (
              <>
                <ButtonLink href="/signup" variant="primary">
                  {t.landing.openCta}
                </ButtonLink>
                <ButtonLink href="#campaigns">{t.landing.seeCampaigns}</ButtonLink>
              </>
            )}
          </div>
          {closed ? (
            <p className="inline-flex items-center gap-2 rounded-full border border-pc-outline-variant bg-pc-card px-3 py-1.5 text-sm">
              <span aria-hidden className="size-2 rounded-full bg-pc-warning ring-2 ring-pc-ink/20" />
              <span className="font-semibold">{paused ? t.landing.signupsPaused : t.landing.signupsSoon}</span>
            </p>
          ) : (
            rules && <Mono className="block text-sm text-pc-muted">{t.landing.heroLine}</Mono>
          )}
        </div>
        <HeroVisual rateSen={heroRate} />
      </section>

      {/* The rules strip (DATA from the server). */}
      <section className="bg-pc-ink">
        <ul className={`${SECTION} grid grid-cols-2 gap-6 py-7 lg:grid-cols-4`}>
          {t.landing.strip.map(([value, caption]) => (
            <li key={caption}>
              <p className="font-pc-mono text-2xl font-bold text-pc-cyan">{text(value)}</p>
              <p className="mt-1 text-sm text-pc-page/75">{caption}</p>
            </li>
          ))}
        </ul>
      </section>

      {/* Open campaigns: one featured, a few in a grid, none as a tidy empty state. */}
      <section id="campaigns" className={`${SECTION} scroll-mt-24 py-14 sm:py-20`}>
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <Eyebrow className="text-pc-primary">{t.landing.openEyebrow}</Eyebrow>
            <h2 className={H2}>{t.landing.openTitle}</h2>
          </div>
          {campaigns && campaigns.length > 1 && (
            <a href="/campaigns" className="text-sm font-semibold text-pc-primary hover:underline">
              {t.landing.seeAll} →
            </a>
          )}
        </div>
        {campaigns === null ? null : campaigns.length === 0 ? (
          <div className="mt-8 flex items-center gap-5 rounded-[8px] border border-dashed border-pc-outline bg-pc-low p-6">
            <span aria-hidden className="relative hidden h-24 w-14 shrink-0 rounded-[6px] bg-pc-on-fixed sm:block">
              <CropMarks inset="left-1.5 top-1.5 right-1.5 bottom-1.5" />
            </span>
            <p className="text-sm text-pc-muted">{t.landing.openEmpty}</p>
          </div>
        ) : campaigns.length === 1 ? (
          <FeaturedCampaign campaign={campaigns[0]} />
        ) : (
          <div className={`mt-8 grid gap-6 sm:grid-cols-2 ${campaigns.length >= 4 ? "lg:grid-cols-4" : "lg:grid-cols-3"}`}>
            {campaigns.map((c) => (
              <CampaignCardTile key={c.id} campaign={c} />
            ))}
          </div>
        )}
      </section>

      {/* How it works: one connected sequence, a small example inline per step. */}
      <section id="how" className="scroll-mt-24 bg-pc-low py-14 sm:py-20">
        <div className={SECTION}>
          <Eyebrow className="text-pc-primary">{t.landing.howEyebrow}</Eyebrow>
          <h2 className={H2}>{t.landing.howTitle}</h2>
          <ol className="relative mt-10 grid gap-10 md:grid-cols-3 md:gap-8">
            <span aria-hidden className="absolute left-5 right-5 top-5 hidden h-0.5 bg-pc-outline-variant md:block" />
            {t.landing.steps.map(([title, body], i) => (
              <li key={title} className="relative">
                <span className="relative grid size-10 place-items-center rounded-full border-2 border-pc-ink bg-pc-primary font-pc-mono font-bold text-pc-on-primary">{i + 1}</span>
                <p className="mt-4 font-pc-display text-xl font-semibold">{title}</p>
                <p className="mt-2 text-sm text-pc-muted">{text(body)}</p>
                <div className="mt-4 flex items-center justify-between gap-3">
                  {i === 0 && (
                    <div className="flex items-center gap-2">
                      <Badge kind="open">{t.site.campaigns.open}</Badge>
                      {rules?.default_rate_sen && <RateBadge sen={rules.default_rate_sen} per={t.site.campaigns.per} />}
                    </div>
                  )}
                  {i === 1 && (
                    <p className="text-xs font-semibold text-pc-success">
                      ✓ {t.landing.hashtagFound} · ✓ {t.landing.labelOn}
                    </p>
                  )}
                  {i === 2 && rules?.default_rate_sen && (
                    <Mono className="text-xs">
                      12,480 ÷ 1,000 × {rm(rules.default_rate_sen)} = <span className="font-bold">{rm(clipWorthSen(12480, rules.default_rate_sen, rules.default_min_views, rules.default_max_per_clip_sen))}</span>
                    </Mono>
                  )}
                  <ExampleTag />
                </div>
              </li>
            ))}
          </ol>
        </div>
      </section>

      {rules && (
        <section id="earnings" className={`${SECTION} scroll-mt-24 py-14 sm:py-20`}>
          <div className="grid gap-8 lg:grid-cols-[1fr_2fr] lg:items-start">
            <div>
              <Eyebrow className="text-pc-primary">{t.landing.calcEyebrow}</Eyebrow>
              <h2 className={H2}>{t.landing.calcTitle}</h2>
              <p className="mt-3 text-pc-muted">{t.landing.calcLead}</p>
              {/* Why PekanClip, folded in: the points the strip above does not already make. */}
              <ul className="mt-6 space-y-4">
                {t.landing.why.slice(0, 3).map(([title, body], i) => (
                  <li key={title} className="flex gap-3">
                    <span aria-hidden className={`mt-0.5 grid size-7 shrink-0 place-items-center rounded-[6px] font-pc-mono text-xs font-bold ${i === 1 ? "bg-pc-fixed text-pc-on-fixed" : "bg-pc-cyan text-pc-on-cyan"}`}>
                      {["✓", "0%", "▶"][i]}
                    </span>
                    <span>
                      <span className="block font-semibold">{title}</span>
                      <span className="block text-sm text-pc-muted">{text(body)}</span>
                    </span>
                  </li>
                ))}
              </ul>
            </div>
            {rules.default_rate_sen && <Calculator rules={rules} />}
          </div>
        </section>
      )}

      <section id="faq" className="scroll-mt-24 border-t border-pc-outline-variant py-14 sm:py-20">
        <div className={`${SECTION} grid gap-8 lg:grid-cols-[1fr_1.6fr]`}>
          <div>
            <Eyebrow className="text-pc-primary">{t.landing.faqEyebrow}</Eyebrow>
            <h2 className={H2}>{t.landing.faqTitle}</h2>
            <div className="mt-5 rounded-[8px] border-l-4 border-pc-warning bg-pc-card p-4">
              <p className="text-xs font-bold uppercase tracking-[0.08em] text-pc-warning-text">{t.landing.houseRules}</p>
              <p className="mt-1 text-sm">{t.landing.rules}</p>
            </div>
          </div>
          <div className="divide-y divide-pc-outline-variant border-y border-pc-outline-variant">
            {t.landing.faq.map(([q, a]) => (
              <details key={q} className="group">
                <summary className="flex cursor-pointer list-none items-center justify-between gap-3 py-3.5 font-semibold marker:hidden group-open:text-pc-primary">
                  {q}
                  <span aria-hidden className="font-pc-mono text-lg">
                    <span className="group-open:hidden">+</span>
                    <span className="hidden group-open:inline">−</span>
                  </span>
                </summary>
                <p className="pb-4 text-sm text-pc-muted">{text(a)}</p>
              </details>
            ))}
          </div>
        </div>
      </section>

      {/* The closing call to action, compact. */}
      <section className={`${SECTION} pb-16`}>
        <div className="relative flex items-center gap-6 overflow-hidden rounded-[8px] bg-pc-ink p-6 sm:p-10">
          <div aria-hidden className="absolute -right-8 top-0 hidden h-full w-[34%] -skew-x-[18deg] bg-pc-primary md:block" />
          <div aria-hidden className="absolute right-[30%] top-0 hidden h-full w-6 -skew-x-[18deg] bg-pc-cyan md:block" />
          <div className="relative max-w-lg">
            <h2 className="font-pc-display text-[28px] font-bold text-pc-page sm:text-[36px]">{t.landing.ctaTitle}</h2>
            <p className="mt-2 text-pc-page/80">{paused ? t.landing.pausedText : closed ? t.landing.closedText : t.landing.ctaText}</p>
            <ButtonLink href={closed ? "#campaigns" : "/signup"} variant="primary" className="mt-5">
              {closed ? t.landing.seeCampaigns : t.landing.openCta}
            </ButtonLink>
          </div>
          {/* eslint-disable-next-line @next/next/no-img-element -- a small static brand asset */}
          <img src="/images/clip/mascot-come-here.webp" alt="" aria-hidden className="relative ml-auto hidden h-[180px] object-contain md:block" />
        </div>
      </section>
    </div>
  );
}
