"use client";

import { useEffect, useState } from "react";
import { CampaignCardTile } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { ButtonLink, Card, Eyebrow, Mono, rm } from "@/components/clip/kit";
import { getOpenCampaigns, getSignupStatus, type CampaignCard, type ClipRules } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 PR 8 (FigCraft v2 "02 Landing"): hero, the rules strip, up to four open campaigns from
 * the API (Open and Almost full only), how it works (no joining, F2), the calculator, why, FAQ and
 * a final call to action. Every rule number comes from the server (F8); no balance card or RM
 * figures in the hero (F9); only facts from ADR-148, no audience numbers or leaderboard.
 */
const SECTION = "mx-auto w-full max-w-6xl px-4 sm:px-6";

function Calculator({ rules }: { rules: ClipRules }) {
  const { t } = useClip();
  const [views, setViews] = useState(25000);
  const [rateSen, setRateSen] = useState(Math.min(Math.max(200, rules.rate_min_sen), rules.rate_max_sen));
  // The crediting rule: floor(views × rate ÷ 1000), in sen (ADR-148 S9).
  const earnedSen = Math.floor((views * rateSen) / 1000);

  return (
    <div className="grid gap-4 lg:grid-cols-[1.4fr_1fr]">
      <Card className="space-y-6 p-6">
        <label className="block">
          <span className="flex items-center justify-between text-sm font-semibold">
            {t.landing.calcViews}
            <Mono className="font-bold">{views.toLocaleString("en-MY")}</Mono>
          </span>
          <input type="range" min={1000} max={500000} step={1000} value={views} onChange={(e) => setViews(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />
        </label>
        <label className="block">
          <span className="flex items-center justify-between text-sm font-semibold">
            {t.landing.calcRate}
            <Mono className="font-bold">{rm(rateSen)}</Mono>
          </span>
          <input type="range" min={rules.rate_min_sen} max={rules.rate_max_sen} step={50} value={rateSen} onChange={(e) => setRateSen(Number(e.target.value))} className="mt-3 w-full accent-pc-primary" />
        </label>
      </Card>
      <div className="flex flex-col justify-between rounded-[8px] border-2 border-pc-ink bg-pc-ink p-6 text-pc-page shadow-pc-4">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.08em] opacity-70">{t.landing.calcResult}</p>
          <p className="mt-2 font-pc-mono text-[40px] font-bold leading-none">{rm(earnedSen)}</p>
        </div>
        <p className="mt-6 text-xs leading-5 opacity-70">{fill(t.landing.calcNote, { days: rules.tracking_days })}</p>
      </div>
    </div>
  );
}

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
    ? { min: rm(rules.rate_min_sen), max: rm(rules.rate_max_sen), days: rules.tracking_days, first: rules.payout_first_day, last: rules.payout_last_day, my: rm(rules.payout_min_my_sen), abroad: rm(rules.payout_min_foreign_sen) }
    : null;
  const text = (s: string) => (vars ? fill(s, vars) : s);

  const cta =
    status?.open === true ? (
      <div className="flex flex-wrap gap-3">
        <ButtonLink href="/signup" variant="primary">
          {t.landing.openCta}
        </ButtonLink>
        <ButtonLink href="#campaigns">{t.landing.seeCampaigns}</ButtonLink>
      </div>
    ) : status?.open === false ? (
      <Card className="max-w-md p-4">
        <p className="font-semibold">{t.landing.closedTitle}</p>
        <p className="mt-1 text-sm text-pc-muted">{t.landing.closedText}</p>
        <ButtonLink href="/login" variant="text" className="mt-2 px-0">
          {t.landing.loginCta}
        </ButtonLink>
      </Card>
    ) : null;

  return (
    <div className="pb-8">
      {/* Hero: no balance card or RM toast (F9); two clip frames instead. */}
      <section className={`${SECTION} grid items-center gap-10 py-12 sm:py-16 lg:grid-cols-[1.2fr_1fr]`}>
        <div className="space-y-5">
          <Eyebrow>{t.landing.eyebrow}</Eyebrow>
          <h1 className="font-pc-display text-[40px] font-bold leading-[1.02] tracking-[-0.03em] sm:text-[64px]">
            {t.landing.titleA}
            <br />
            <span className="text-pc-primary">{t.landing.titleAccent}</span>
          </h1>
          <p className="max-w-xl text-base leading-7 text-pc-muted">{t.landing.lead}</p>
          <div className="pt-1">{cta}</div>
        </div>
        <div aria-hidden className="relative mx-auto flex h-[360px] w-full max-w-sm items-center justify-center">
          {[
            "-rotate-6 -translate-x-16",
            "rotate-3 translate-x-14 translate-y-6",
          ].map((pos, i) => (
            <div key={i} className={`absolute h-[320px] w-[180px] rounded-[8px] border-2 border-pc-ink bg-pc-on-fixed shadow-pc-8 ${pos}`}>
              <span className="absolute left-3 top-3 size-5 border-l-[3px] border-t-[3px] border-pc-cyan" />
              <span className="absolute right-3 top-3 size-5 border-r-[3px] border-t-[3px] border-pc-cyan" />
              <span className="absolute bottom-3 left-3 size-5 border-b-[3px] border-l-[3px] border-pc-cyan" />
              <span className="absolute bottom-3 right-3 size-5 border-b-[3px] border-r-[3px] border-pc-cyan" />
            </div>
          ))}
        </div>
      </section>

      {/* Rules strip (DATA from the server). */}
      <section className="border-y-2 border-pc-ink bg-pc-ink">
        <ul className={`${SECTION} grid grid-cols-2 gap-px py-4 lg:grid-cols-4`}>
          {t.landing.facts.map((f) => (
            <li key={f} className="px-2 py-2 text-center font-pc-mono text-sm font-semibold text-pc-page">
              {text(f)}
            </li>
          ))}
        </ul>
      </section>

      {/* Open campaigns from the API, Open and Almost full only. */}
      <section id="campaigns" className={`${SECTION} scroll-mt-6 py-14`}>
        <Eyebrow>{t.landing.openEyebrow}</Eyebrow>
        <h2 className="mt-2 font-pc-display text-[28px] font-semibold">{t.landing.openTitle}</h2>
        {campaigns !== null && campaigns.length === 0 ? (
          <p className="mt-6 rounded-[8px] border-2 border-dashed border-pc-ink bg-pc-low p-6 text-sm text-pc-muted">{t.landing.openEmpty}</p>
        ) : (
          <div className="mt-6 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
            {(campaigns ?? []).map((c) => (
              <CampaignCardTile key={c.id} campaign={c} />
            ))}
          </div>
        )}
      </section>

      {/* How it works: pick, post and submit, earn (no joining). */}
      <section className={`${SECTION} py-14`}>
        <Eyebrow>{t.landing.howEyebrow}</Eyebrow>
        <h2 className="mt-2 font-pc-display text-[28px] font-semibold">{t.landing.howTitle}</h2>
        <p className="mt-2 max-w-2xl text-pc-muted">{t.landing.howLead}</p>
        <ol className="mt-8 grid gap-6 md:grid-cols-3">
          {t.landing.steps.map(([title, body], i) => (
            <Card as="li" key={title} className="p-6">
              <span className="grid size-9 place-items-center rounded-full border-2 border-pc-ink bg-pc-cyan font-pc-mono font-bold text-pc-on-cyan">{i + 1}</span>
              <p className="mt-4 font-pc-display text-xl font-semibold">{title}</p>
              <p className="mt-2 text-sm text-pc-muted">{text(body)}</p>
            </Card>
          ))}
        </ol>
      </section>

      {rules && (
        <section className={`${SECTION} py-14`}>
          <Eyebrow>{t.landing.calcEyebrow}</Eyebrow>
          <h2 className="mt-2 font-pc-display text-[28px] font-semibold">{t.landing.calcTitle}</h2>
          <p className="mb-8 mt-2 max-w-2xl text-pc-muted">{t.landing.calcLead}</p>
          <Calculator rules={rules} />
        </section>
      )}

      <section className={`${SECTION} py-14`}>
        <Eyebrow>{t.landing.whyEyebrow}</Eyebrow>
        <h2 className="mt-2 font-pc-display text-[28px] font-semibold">{t.landing.whyTitle}</h2>
        <div className="mt-8 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
          {t.landing.why.map(([title, body]) => (
            <Card key={title} className="p-6">
              <p className="font-pc-display text-lg font-semibold">{title}</p>
              <p className="mt-2 text-sm text-pc-muted">{text(body)}</p>
            </Card>
          ))}
        </div>
      </section>

      <section className={`${SECTION} grid gap-8 py-14 lg:grid-cols-[1fr_1.4fr]`}>
        <div>
          <Eyebrow>{t.landing.faqEyebrow}</Eyebrow>
          <h2 className="mt-2 font-pc-display text-[28px] font-semibold">{t.landing.faqTitle}</h2>
          <p className="mt-4 rounded-[8px] border-2 border-pc-ink bg-pc-warning p-4 text-sm font-semibold text-pc-ink">{t.landing.rules}</p>
        </div>
        <div className="space-y-3">
          {t.landing.faq.map(([q, a]) => (
            <details key={q} className="group rounded-[8px] border-2 border-pc-ink bg-pc-card p-4 shadow-pc-2">
              <summary className="cursor-pointer list-none font-semibold marker:hidden">
                <span className="mr-2 inline-block font-pc-mono text-pc-primary group-open:rotate-45">+</span>
                {q}
              </summary>
              <p className="mt-2 text-sm text-pc-muted">{text(a)}</p>
            </details>
          ))}
        </div>
      </section>

      <section className={`${SECTION} py-14`}>
        <div className="rounded-[8px] border-2 border-pc-ink bg-pc-fixed p-8 shadow-pc-8 sm:p-12">
          <h2 className="font-pc-display text-[32px] font-bold text-pc-on-fixed">{t.landing.ctaTitle}</h2>
          <p className="mt-3 max-w-xl text-pc-on-fixed">{status?.open === false ? t.landing.closedText : t.landing.ctaText}</p>
          {status?.open && (
            <ButtonLink href="/signup" variant="primary" className="mt-6">
              {t.landing.openCta}
            </ButtonLink>
          )}
        </div>
      </section>
    </div>
  );
}
