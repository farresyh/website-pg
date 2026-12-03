"use client";

import { useEffect, useState } from "react";
import { CampaignCardTile } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Badge, ButtonLink, Card, Eyebrow, Mono, RateBadge, rm, rmShort } from "@/components/clip/kit";
import { getOpenCampaigns, getSignupStatus, type CampaignCard, type ClipRules } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 PR 8 follow-up (FigCraft v2 "02 Landing", frames 496 / 914): hero with the mascot in a
 * clip frame, the ink rules strip, up to four open campaigns from the API (Open and Almost full
 * only), how it works with a small mock per step, the monthly calculator, why, FAQ and the ink
 * call to action. Every rule number comes from the server (F8); no balance card or RM toast in
 * the hero (F9); sample content carries an "Example" tag and is never data.
 */
const SECTION = "mx-auto w-full max-w-6xl px-4 sm:px-6";

/** The clip frame's four cyan crop marks (design system: the "clip frame" signature). */
function CropMarks({ size = "size-6", inset = "3" }: { size?: string; inset?: "3" | "4" }) {
  const pos = inset === "4" ? ["left-4 top-4", "right-4 top-4", "bottom-4 left-4", "bottom-4 right-4"] : ["left-3 top-3", "right-3 top-3", "bottom-3 left-3", "bottom-3 right-3"];
  const edges = ["border-l-[3px] border-t-[3px]", "border-r-[3px] border-t-[3px]", "border-b-[3px] border-l-[3px]", "border-b-[3px] border-r-[3px]"];
  return (
    <>
      {pos.map((p, i) => (
        <span key={p} aria-hidden className={`absolute ${p} ${size} ${edges[i]} border-pc-cyan`} />
      ))}
    </>
  );
}

function ExampleTag() {
  const { t } = useClip();
  return <span className="rounded-[4px] border border-dashed border-pc-outline px-1.5 py-0.5 font-pc-mono text-[10px] uppercase tracking-[0.06em] text-pc-muted">{t.landing.example}</span>;
}

function Hero({ rules, cta }: { rules: ClipRules | null; cta: React.ReactNode }) {
  const { t } = useClip();
  return (
    <section className={`${SECTION} grid items-center gap-12 py-12 sm:py-20 lg:grid-cols-[1.15fr_1fr]`}>
      <div className="space-y-6">
        <span className="inline-block -rotate-1 rounded-[4px] border-2 border-pc-ink bg-pc-warning px-2 py-1 font-pc-body text-[11px] font-bold uppercase tracking-[0.08em]">{t.landing.eyebrow}</span>
        <h1 className="font-pc-display text-[44px] font-bold leading-[1.02] tracking-[-0.03em] sm:text-[64px]">
          {t.landing.titleA}
          <br />
          {t.landing.titleAccent}
        </h1>
        <p className="max-w-xl text-base leading-7 text-pc-muted sm:text-lg">{t.landing.lead}</p>
        <div>{cta}</div>
        {rules && <Mono className="block text-sm text-pc-muted">{t.landing.heroLine}</Mono>}
      </div>

      <div aria-hidden className="relative mx-auto h-[380px] w-full max-w-[320px] sm:h-[500px] sm:max-w-[420px]">
        {/* The back clip frame: cyan, tilted. */}
        <div className="absolute left-2 top-10 h-[300px] w-[180px] -rotate-6 rounded-[8px] border-2 border-pc-ink bg-pc-cyan shadow-pc-8 sm:left-0 sm:top-12 sm:h-[400px] sm:w-[250px]">
          <CropMarks />
        </div>
        {/* The front clip frame: violet, the mascot holding a phone, the rate badge and a timer. */}
        <div className="absolute right-2 top-0 h-[350px] w-[220px] rotate-3 overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-primary shadow-pc-8 sm:right-0 sm:h-[460px] sm:w-[290px]">
          <CropMarks inset="4" />
          {/* eslint-disable-next-line @next/next/no-img-element -- a small static brand asset */}
          <img src="/images/clip/mascot-phone.webp" alt="" className="absolute bottom-0 left-1/2 h-[88%] -translate-x-1/2 object-contain" />
          <span className="absolute left-6 top-6">
            <Badge kind="open">{t.site.campaigns.open}</Badge>
          </span>
          <span className="absolute right-6 top-6 rounded-[4px] bg-pc-ink px-1.5 py-0.5 font-pc-mono text-[11px] font-bold text-pc-page">0:32</span>
        </div>
          {rules && (
            <span className="absolute -right-2 top-16 z-10 rotate-[-4deg]">
              <RateBadge sen={Math.min(Math.max(200, rules.rate_min_sen), rules.rate_max_sen)} per={t.site.campaigns.per} />
            </span>
          )}
      </div>
    </section>
  );
}

function Calculator({ rules }: { rules: ClipRules }) {
  const { t } = useClip();
  const [views, setViews] = useState(25000);
  const [rateSen, setRateSen] = useState(Math.min(Math.max(200, rules.rate_min_sen), rules.rate_max_sen));
  const [clips, setClips] = useState(4);
  // The crediting rule per clip: floor(views × rate ÷ 1000), in sen (ADR-148 S9).
  const monthSen = Math.floor((views * rateSen) / 1000) * clips;

  const slider = (label: string, value: string, input: React.ReactNode, range: string) => (
    <label className="block">
      <span className="flex items-center justify-between text-sm font-semibold">
        {label}
        <Mono className="font-bold">{value}</Mono>
      </span>
      {input}
      <Mono className="mt-1 block text-[11px] text-pc-muted">{range}</Mono>
    </label>
  );

  return (
    <div className="grid gap-6 lg:grid-cols-[1.4fr_1fr]">
      <Card className="space-y-6 p-6">
        {slider(
          t.landing.calcViews,
          views.toLocaleString("en-MY"),
          <input type="range" min={1000} max={100000} step={1000} value={views} onChange={(e) => setViews(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />,
          "1K — 100K",
        )}
        {slider(
          t.landing.calcRate,
          rm(rateSen),
          <input type="range" min={rules.rate_min_sen} max={rules.rate_max_sen} step={50} value={rateSen} onChange={(e) => setRateSen(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />,
          `${rm(rules.rate_min_sen)} — ${rm(rules.rate_max_sen)}`,
        )}
        {slider(t.landing.calcClips, String(clips), <input type="range" min={1} max={20} value={clips} onChange={(e) => setClips(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />, "1 — 20")}
      </Card>
      <div className="flex flex-col justify-between rounded-[8px] border-2 border-pc-ink bg-pc-ink p-6 text-pc-page shadow-pc-4">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.08em] opacity-70">{t.landing.calcMonth}</p>
          <p className="mt-3 font-pc-mono text-[44px] font-bold leading-none text-pc-cyan sm:text-[52px]">{rm(monthSen)}</p>
          <Mono className="mt-3 block text-xs opacity-80">
            {views.toLocaleString("en-MY")} views × {rm(rateSen)} ÷ 1,000 × {clips} clips
          </Mono>
        </div>
        <p className="mt-6 text-xs leading-5 opacity-70">{fill(t.landing.calcNote, { days: rules.tracking_days })}</p>
      </div>
    </div>
  );
}

const WHY_ICON = ["✓", "0%", "▶", "RM"];
const WHY_TONE = ["bg-pc-cyan text-pc-on-cyan", "bg-pc-fixed text-pc-on-fixed", "bg-pc-cyan text-pc-on-cyan", "bg-pc-fixed text-pc-on-fixed"];

export default function Landing() {
  const { t } = useClip();
  const [status, setStatus] = useState<{ open: boolean; rules: ClipRules } | null>(null);
  const [campaigns, setCampaigns] = useState<CampaignCard[] | null>(null);

  useEffect(() => {
    getSignupStatus().then((s) => setStatus({ open: s.open, rules: s.rules }), () => null);
    getOpenCampaigns().then((r) => setCampaigns(r.campaigns), () => setCampaigns([]));
  }, []);

  const rules = status?.rules ?? null;
  const vars = rules
    ? { min: rmShort(rules.rate_min_sen), max: rmShort(rules.rate_max_sen), days: rules.tracking_days, first: rules.payout_first_day, last: rules.payout_last_day, my: rmShort(rules.payout_min_my_sen), abroad: rmShort(rules.payout_min_foreign_sen) }
    : null;
  const text = (s: string) => (vars ? fill(s, vars) : s);

  const cta =
    status?.open === false ? (
      <Card className="max-w-md p-4">
        <p className="font-semibold">{t.landing.closedTitle}</p>
        <p className="mt-1 text-sm text-pc-muted">{t.landing.closedText}</p>
        <div className="mt-3 flex flex-wrap gap-3">
          <ButtonLink href="#campaigns">{t.landing.seeCampaigns}</ButtonLink>
          <ButtonLink href="/login" variant="text">
            {t.landing.loginCta}
          </ButtonLink>
        </div>
      </Card>
    ) : (
      <div className="flex flex-wrap gap-3">
        <ButtonLink href="/signup" variant="primary">
          {t.landing.openCta}
        </ButtonLink>
        <ButtonLink href="#campaigns">{t.landing.seeCampaigns}</ButtonLink>
      </div>
    );

  return (
    <div>
      <Hero rules={rules} cta={cta} />

      {/* The ink rules strip: big cyan mono values, all from the server (F8). */}
      <section className="border-y-2 border-pc-ink bg-pc-ink">
        <ul className={`${SECTION} grid grid-cols-2 gap-6 py-8 lg:grid-cols-4`}>
          {t.landing.strip.map(([value, caption]) => (
            <li key={caption}>
              <p className="font-pc-mono text-2xl font-bold text-pc-cyan sm:text-[28px]">{text(value)}</p>
              <p className="mt-1 text-sm text-pc-page/75">{caption}</p>
            </li>
          ))}
        </ul>
      </section>

      {/* Open campaigns from the API, Open and Almost full only; empty frames when none is open. */}
      <section id="campaigns" className={`${SECTION} scroll-mt-6 py-16 sm:py-20`}>
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <Eyebrow className="text-pc-primary">{t.landing.openEyebrow}</Eyebrow>
            <h2 className="mt-2 font-pc-display text-[30px] font-bold tracking-[-0.02em] sm:text-[40px]">{t.landing.openTitle}</h2>
          </div>
          <a href="/campaigns" className="text-sm font-semibold uppercase text-pc-primary hover:underline">
            {t.landing.seeAll} →
          </a>
        </div>
        {campaigns !== null && campaigns.length === 0 ? (
          <div className="mt-8 grid grid-cols-2 gap-4 sm:gap-6 lg:grid-cols-4">
            {["bg-pc-on-fixed", "bg-pc-ink", "bg-pc-primary", "bg-pc-teal"].map((tone) => (
              <div key={tone} aria-hidden className={`relative aspect-[3/4] rounded-[8px] border-2 border-dashed border-pc-ink opacity-80 ${tone}`}>
                <CropMarks />
              </div>
            ))}
            <p className="col-span-2 text-sm text-pc-muted lg:col-span-4">{t.landing.openEmpty}</p>
          </div>
        ) : (
          <div className="mt-8 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
            {(campaigns ?? []).map((c) => (
              <CampaignCardTile key={c.id} campaign={c} />
            ))}
          </div>
        )}
      </section>

      {/* How it works: a small mock per step, each tagged as an example. */}
      <section id="how" className="scroll-mt-6 border-y-2 border-pc-ink bg-pc-container py-16 sm:py-20">
        <div className={SECTION}>
          <Eyebrow className="text-pc-primary">{t.landing.howEyebrow}</Eyebrow>
          <h2 className="mt-2 font-pc-display text-[30px] font-bold tracking-[-0.02em] sm:text-[40px]">{t.landing.howTitle}</h2>
          <ol className="mt-10 grid gap-6 md:grid-cols-3">
            {t.landing.steps.map(([title, body], i) => (
              <Card as="li" key={title} className="flex flex-col p-6">
                <span className="font-pc-mono text-[40px] font-bold leading-none text-pc-primary">0{i + 1}</span>
                <p className="mt-4 font-pc-display text-xl font-semibold">{title}</p>
                <p className="mt-2 flex-1 text-sm text-pc-muted">{text(body)}</p>
                <div className="mt-5 rounded-[6px] border-2 border-pc-ink bg-pc-low p-3">
                  {i === 0 && rules && (
                    <div className="space-y-2">
                      <div className="flex flex-wrap items-center gap-2">
                        <Badge kind="open">{t.site.campaigns.open}</Badge>
                        <RateBadge sen={200} per={t.site.campaigns.per} />
                      </div>
                      <div className="h-2.5 overflow-hidden rounded-[3px] border-2 border-pc-ink bg-pc-container">
                        <div className="h-full w-2/5 bg-pc-cyan" />
                      </div>
                    </div>
                  )}
                  {i === 1 && (
                    <div className="space-y-2">
                      <Mono className="block truncate rounded-[4px] border-2 border-pc-ink bg-pc-card px-2 py-1.5 text-xs text-pc-muted">tiktok.com/@you/video/…</Mono>
                      <p className="text-xs font-semibold text-pc-success">
                        ✓ {t.landing.hashtagFound} · ✓ {t.landing.labelOn}
                      </p>
                    </div>
                  )}
                  {i === 2 && <Mono className="block text-xs">12,480 views ÷ 1,000 × {rm(200)} = <span className="text-base font-bold">{rm(Math.floor((12480 * 200) / 1000))}</span></Mono>}
                  <div className="mt-2 text-right">
                    <ExampleTag />
                  </div>
                </div>
              </Card>
            ))}
          </ol>
        </div>
      </section>

      {rules && (
        <section id="earnings" className={`${SECTION} scroll-mt-6 py-16 sm:py-20`}>
          <Eyebrow className="text-pc-primary">{t.landing.calcEyebrow}</Eyebrow>
          <h2 className="mt-2 font-pc-display text-[30px] font-bold tracking-[-0.02em] sm:text-[40px]">{t.landing.calcTitle}</h2>
          <p className="mb-8 mt-2 max-w-2xl text-pc-muted">{t.landing.calcLead}</p>
          <Calculator rules={rules} />
        </section>
      )}

      <section className="border-y-2 border-pc-ink bg-pc-container py-16 sm:py-20">
        <div className={SECTION}>
          <Eyebrow className="text-pc-primary">{t.landing.whyEyebrow}</Eyebrow>
          <h2 className="mt-2 font-pc-display text-[30px] font-bold tracking-[-0.02em] sm:text-[40px]">{t.landing.whyTitle}</h2>
          <div className="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
            {t.landing.why.map(([title, body], i) => (
              <Card key={title} className="p-6">
                <span aria-hidden className={`grid size-10 place-items-center rounded-[6px] border-2 border-pc-ink font-pc-mono text-sm font-bold ${WHY_TONE[i % 4]}`}>{WHY_ICON[i % 4]}</span>
                <p className="mt-4 font-pc-display text-lg font-semibold">{title}</p>
                <p className="mt-2 text-sm text-pc-muted">{text(body)}</p>
              </Card>
            ))}
          </div>
        </div>
      </section>

      <section id="faq" className={`${SECTION} grid scroll-mt-6 gap-10 py-16 sm:py-20 lg:grid-cols-[1fr_1.5fr]`}>
        <div>
          <Eyebrow className="text-pc-primary">{t.landing.faqEyebrow}</Eyebrow>
          <h2 className="mt-2 font-pc-display text-[30px] font-bold tracking-[-0.02em] sm:text-[40px]">{t.landing.faqTitle}</h2>
          <div className="mt-6 rounded-[8px] border-2 border-pc-ink bg-pc-warning p-4 shadow-pc-4">
            <p className="text-xs font-bold uppercase tracking-[0.08em]">{t.landing.houseRules}</p>
            <p className="mt-1 text-sm">{t.landing.rules}</p>
          </div>
        </div>
        <div className="overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-card shadow-pc-4">
          {t.landing.faq.map(([q, a]) => (
            <details key={q} className="group border-b-2 border-pc-ink last:border-b-0 open:bg-pc-fixed">
              <summary className="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 font-semibold marker:hidden">
                {q}
                <span aria-hidden className="font-pc-mono text-lg">
                  <span className="group-open:hidden">+</span>
                  <span className="hidden group-open:inline">−</span>
                </span>
              </summary>
              <p className="px-5 pb-4 text-sm">{text(a)}</p>
            </details>
          ))}
        </div>
      </section>

      {/* The ink call to action: violet and cyan stripes and the mascot. */}
      <section className={`${SECTION} pb-20`}>
        <div className="relative overflow-hidden rounded-[8px] border-2 border-pc-ink bg-pc-ink p-8 shadow-pc-8 sm:p-12">
          <div aria-hidden className="absolute -right-10 top-0 hidden h-full w-[46%] -skew-x-[18deg] bg-pc-primary md:block" />
          <div aria-hidden className="absolute right-[38%] top-0 hidden h-full w-10 -skew-x-[18deg] bg-pc-cyan md:block" />
          {/* eslint-disable-next-line @next/next/no-img-element -- a small static brand asset */}
          <img src="/images/clip/mascot-come-here.webp" alt="" className="absolute bottom-0 right-8 hidden h-[110%] max-h-[280px] object-contain md:block" />
          <div className="relative max-w-lg">
            <h2 className="font-pc-display text-[32px] font-bold text-pc-page sm:text-[40px]">{t.landing.ctaTitle}</h2>
            <p className="mt-3 text-pc-page/80">{status?.open === false ? t.landing.closedText : t.landing.ctaText}</p>
            {status?.open !== false && (
              <ButtonLink href="/signup" variant="primary" className="mt-6">
                {t.landing.openCta}
              </ButtonLink>
            )}
          </div>
        </div>
      </section>
    </div>
  );
}
