"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useClip } from "@/components/clip/ClipLocale";
import { buttonClass } from "@/components/composites";
import { getSignupStatus } from "@/lib/clip/api";
import type { Dictionary } from "@/lib/clip/i18n";

/**
 * ADR-148 (PekanClip): the public front page, structured like the reference (hero, how it works,
 * why, earnings calculator, questions, call to action). Only facts from ADR-148: no audience
 * numbers, testimonials or leaderboard (YouTube's policies forbid ranking channels by views). The
 * product previews are labelled as examples.
 */
const SECTION = "mx-auto w-full max-w-6xl px-4 sm:px-6";
const EYEBROW = "text-xs font-semibold uppercase tracking-[0.1em] text-ink-subtle";
const H2 = "mt-2 text-[26px] font-[650] leading-8 tracking-[-0.02em] text-ink";

function ExampleTag({ t }: { t: Dictionary }) {
  return <span className="rounded bg-canvas px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-[0.06em] text-ink-subtle">{t.landing.preview.example}</span>;
}

function CampaignPreview({ t }: { t: Dictionary }) {
  return (
    <div className="rounded-xl border border-border bg-surface p-4">
      <div className="flex items-center justify-between gap-2">
        <p className="text-sm font-semibold text-ink">{t.landing.preview.campaignName}</p>
        <span className="rounded-md bg-cyan-600 px-2 py-0.5 text-xs font-semibold text-on-cyan">{t.landing.preview.rate}</span>
      </div>
      <div className="mt-3 h-1.5 overflow-hidden rounded-full bg-subtle">
        <div className="h-full w-2/5 rounded-full bg-cyan-600" />
      </div>
      <p className="mt-1.5 text-xs text-ink-subtle">{t.landing.preview.budgetUsed}</p>
    </div>
  );
}

function SubmitPreview({ t }: { t: Dictionary }) {
  return (
    <div className="rounded-xl border border-border bg-surface p-4">
      <div className="flex gap-2">
        <span className="min-w-0 flex-1 truncate rounded-lg border border-border px-3 py-2 text-xs text-ink-subtle">{t.landing.preview.linkPlaceholder}</span>
        <span className="rounded-lg bg-ink px-3 py-2 text-xs font-semibold text-surface">{t.landing.preview.submit}</span>
      </div>
      <p className="mt-2 text-xs font-medium text-success-ink">✓ {t.landing.preview.passed}</p>
    </div>
  );
}

function BalancePreview({ t }: { t: Dictionary }) {
  return (
    <div className="rounded-xl border border-border bg-surface p-4">
      <p className="text-[11px] font-semibold uppercase tracking-[0.08em] text-ink-subtle">{t.landing.preview.balanceLabel}</p>
      <p className="mt-1 text-2xl font-[650] tracking-[-0.02em] text-ink">RM186.40</p>
      <p className="mt-1 text-xs text-ink-subtle">{t.landing.preview.payout}</p>
    </div>
  );
}

const PREVIEWS = [CampaignPreview, SubmitPreview, BalancePreview];

function formatRm(sen: number): string {
  return `RM${(sen / 100).toLocaleString("en-MY", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function Calculator({ t }: { t: Dictionary }) {
  const [views, setViews] = useState(25000);
  const [rateSen, setRateSen] = useState(200);
  // The crediting rule: floor(views × rate ÷ 1000), in sen (ADR-148 2026-12-01 addendum S9).
  const earnedSen = Math.floor((views * rateSen) / 1000);

  return (
    <div className="grid gap-4 lg:grid-cols-[1.4fr_1fr]">
      <div className="space-y-6 rounded-2xl border border-border bg-surface p-6">
        <label className="block">
          <span className="flex items-center justify-between text-sm font-medium text-ink">
            {t.landing.calcViews}
            <span className="font-semibold tabular-nums">{views.toLocaleString("en-MY")}</span>
          </span>
          <input type="range" min={1000} max={500000} step={1000} value={views} onChange={(e) => setViews(Number(e.target.value))} className="mt-3 w-full accent-cyan-600" />
        </label>
        <label className="block">
          <span className="flex items-center justify-between text-sm font-medium text-ink">
            {t.landing.calcRate}
            <span className="font-semibold tabular-nums">{formatRm(rateSen)}</span>
          </span>
          <input type="range" min={100} max={500} step={50} value={rateSen} onChange={(e) => setRateSen(Number(e.target.value))} className="mt-3 w-full accent-cyan-600" />
        </label>
      </div>
      <div className="flex flex-col justify-between rounded-2xl bg-ink p-6 text-surface">
        <div>
          <p className="text-[11px] font-semibold uppercase tracking-[0.1em] opacity-70">{t.landing.calcResult}</p>
          <p className="mt-2 text-[40px] font-[650] leading-none tracking-[-0.03em] tabular-nums">{formatRm(earnedSen)}</p>
        </div>
        <p className="mt-6 text-xs leading-5 opacity-70">{t.landing.calcNote}</p>
      </div>
    </div>
  );
}

export default function Landing() {
  const { t } = useClip();
  const [open, setOpen] = useState<boolean | null>(null);

  useEffect(() => {
    getSignupStatus().then((s) => setOpen(s.open), () => setOpen(false));
  }, []);

  const cta =
    open === true ? (
      <div className="flex flex-wrap gap-3">
        <Link href="/signup" className={buttonClass("primary")}>
          {t.landing.openCta}
        </Link>
        <Link href="/login" className={buttonClass("secondary")}>
          {t.landing.loginCta}
        </Link>
      </div>
    ) : open === false ? (
      <div className="max-w-md rounded-xl border border-border bg-surface px-4 py-3">
        <p className="text-sm font-semibold text-ink">{t.landing.closedTitle}</p>
        <p className="mt-1 text-sm text-ink-muted">{t.landing.closedText}</p>
      </div>
    ) : null;

  return (
    <div className="pb-4">
      {/* Hero */}
      <section className={`${SECTION} grid items-center gap-10 py-12 sm:py-16 lg:grid-cols-[1.15fr_1fr]`}>
        <div className="space-y-5">
          <p className={EYEBROW}>{t.landing.eyebrow}</p>
          <h1 className="text-[40px] font-[700] leading-[1.05] tracking-[-0.035em] text-ink sm:text-[56px]">
            {t.landing.titleA}
            <br />
            <span className="text-cyan-600">{t.landing.titleAccent}</span>
          </h1>
          <p className="max-w-xl text-base leading-7 text-ink-muted">{t.landing.lead}</p>
          <div className="pt-1">{cta}</div>
        </div>
        <div className="relative rounded-3xl border border-border bg-subtle p-5 sm:p-6">
          <div className="absolute right-5 top-5">
            <ExampleTag t={t} />
          </div>
          <div className="space-y-3 pt-6">
            <CampaignPreview t={t} />
            <SubmitPreview t={t} />
            <BalancePreview t={t} />
          </div>
        </div>
      </section>

      {/* Facts */}
      <section className="border-y border-border bg-surface">
        <ul className={`${SECTION} grid grid-cols-2 gap-px py-5 text-center sm:grid-cols-4`}>
          {t.landing.facts.map((fact) => (
            <li key={fact} className="px-2 py-1 text-sm font-semibold text-ink">
              {fact}
            </li>
          ))}
        </ul>
      </section>

      {/* How it works */}
      <section className={`${SECTION} py-14`}>
        <p className={EYEBROW}>{t.landing.howEyebrow}</p>
        <h2 className={H2}>{t.landing.howTitle}</h2>
        <p className="mt-2 text-sm text-ink-muted">{t.landing.howLead}</p>
        <ol className="mt-8 grid gap-4 md:grid-cols-3">
          {t.landing.steps.map(([title, text], i) => {
            const Preview = PREVIEWS[i];
            return (
              <li key={title} className="flex flex-col rounded-2xl border border-border bg-surface p-6">
                <span className="text-[32px] font-[700] leading-none tracking-[-0.03em] text-cyan-600">0{i + 1}</span>
                <p className="mt-4 text-base font-semibold text-ink">{title}</p>
                <p className="mt-1.5 flex-1 text-sm leading-6 text-ink-muted">{text}</p>
                <div className="mt-5 rounded-xl bg-subtle p-3">
                  <Preview t={t} />
                </div>
              </li>
            );
          })}
        </ol>
      </section>

      {/* Why */}
      <section className="border-y border-border bg-surface">
        <div className={`${SECTION} py-14`}>
          <p className={EYEBROW}>{t.landing.whyEyebrow}</p>
          <h2 className={H2}>{t.landing.whyTitle}</h2>
          <ul className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {t.landing.why.map(([title, text]) => (
              <li key={title} className="rounded-2xl border border-border bg-canvas p-5">
                <p className="text-sm font-semibold text-ink">{title}</p>
                <p className="mt-1.5 text-sm leading-6 text-ink-muted">{text}</p>
              </li>
            ))}
          </ul>
        </div>
      </section>

      {/* Calculator */}
      <section className={`${SECTION} py-14`}>
        <p className={EYEBROW}>{t.landing.calcEyebrow}</p>
        <h2 className={H2}>{t.landing.calcTitle}</h2>
        <p className="mb-8 mt-2 text-sm text-ink-muted">{t.landing.calcLead}</p>
        <Calculator t={t} />
      </section>

      {/* Questions */}
      <section className="border-t border-border bg-surface">
        <div className={`${SECTION} grid gap-8 py-14 lg:grid-cols-[1fr_2fr]`}>
          <div>
            <p className={EYEBROW}>{t.landing.faqEyebrow}</p>
            <h2 className={H2}>{t.landing.faqTitle}</h2>
            <p className="mt-3 text-sm leading-6 text-ink-muted">{t.landing.rules}</p>
          </div>
          <div className="divide-y divide-border rounded-2xl border border-border">
            {t.landing.faq.map(([question, answer]) => (
              <details key={question} className="group px-5 py-4">
                <summary className="flex cursor-pointer list-none items-center justify-between gap-4 text-sm font-semibold text-ink">
                  {question}
                  <span className="text-ink-subtle transition-transform group-open:rotate-45">+</span>
                </summary>
                <p className="mt-2 text-sm leading-6 text-ink-muted">{answer}</p>
              </details>
            ))}
          </div>
        </div>
      </section>

      {/* Call to action */}
      <section className={`${SECTION} py-14`}>
        <div className="flex flex-col items-start gap-5 rounded-3xl bg-ink px-6 py-10 text-surface sm:flex-row sm:items-center sm:justify-between sm:px-10">
          <div>
            <h2 className="text-[26px] font-[650] leading-8 tracking-[-0.02em]">{t.landing.ctaTitle}</h2>
            <p className="mt-2 max-w-lg text-sm leading-6 opacity-75">{open === false ? t.landing.closedText : t.landing.ctaText}</p>
          </div>
          {open === true && (
            <Link href="/signup" className={buttonClass("primary")}>
              {t.landing.openCta}
            </Link>
          )}
        </div>
      </section>
    </div>
  );
}
