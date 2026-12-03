"use client";

import { useEffect, useState } from "react";
import { CampaignRow, ClipRow, LadderCard, monthLabel, NextPayoutCard } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { ButtonLink, Card, EmptyState, Loading, MetricTile, Notice, PageTitle, rm, SectionTitle, views } from "@/components/clip/kit";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { getOverview, type Overview } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 PR 8 (FigCraft v2 "03 Overview", F2, F3, G2): metrics, the money ladder, the next
 * payout, recent clips and "Your campaigns"; a new clipper sees the two-step checklist instead.
 */
export default function ClipOverviewPage() {
  const { locale, t } = useClip();
  const o = t.site.overview;
  const session = useClipSession();
  const rules = useClipRules();
  const [data, setData] = useState<Overview | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!session) return;
    (async () => {
      try {
        setData(await getOverview(session.token));
      } catch {
        setFailed(true);
      }
    })();
  }, [session]);

  if (failed) return <Notice tone="danger">{t.common.networkError}</Notice>;
  if (!data || !session) return <Loading label={t.common.loading} />;

  const zero = data.metrics.clips_submitted === 0;
  const window = { first: rules?.payout_first_day ?? "", last: rules?.payout_last_day ?? "", month: monthLabel(data.next_payout.period, locale) };
  const done = Number(data.has_connected_account) + Number(!zero);

  return (
    <div className="space-y-8">
      <PageTitle
        title={fill(o.welcome, { name: session.clipper.display_name })}
        lead={o.lead}
        action={
          <ButtonLink href="/campaigns" variant="primary">
            {o.browse}
          </ButtonLink>
        }
      />

      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <MetricTile label={o.views} value={views(data.metrics.views_30d)} hint={o.viewsHint} />
        <MetricTile label={o.earned} value={rm(data.metrics.earned_this_month_sen)} hint={o.earnedHint} tone={data.metrics.earned_this_month_sen < 0 ? "danger" : undefined} />
        <MetricTile label={t.site.ladder.readyTitle} value={rm(data.metrics.ready_sen)} hint={fill(o.readyHint, window)} tone={data.metrics.ready_sen < 0 ? "danger" : undefined} />
        <MetricTile label={o.clips} value={String(data.metrics.clips_submitted)} hint={fill(o.clipsHint, { n: data.your_campaigns.length })} />
      </div>

      {zero && (
        <Card className="p-5 md:p-6">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-pc-display text-xl font-semibold">{o.startTitle}</h2>
            <p className="font-pc-mono text-sm text-pc-muted">{fill(o.checklist, { done })}</p>
          </div>
          <ol className="mt-4 space-y-3">
            {[
              { title: o.step1Title, text: o.step1Text, ok: data.has_connected_account, href: "/accounts", cta: o.connect },
              { title: o.step2Title, text: o.step2Text, ok: false, href: "/campaigns", cta: o.browse },
            ].map((step, i) => (
              <li key={step.title} className="flex flex-wrap items-center gap-4 rounded-[8px] border-2 border-pc-ink bg-pc-card p-4">
                <span className={`grid size-8 shrink-0 place-items-center rounded-full border-2 border-pc-ink font-pc-mono text-sm font-bold ${step.ok ? "bg-pc-success text-pc-on-primary" : "bg-pc-cyan text-pc-on-cyan"}`}>
                  {step.ok ? "✓" : i + 1}
                </span>
                <div className="min-w-0 flex-1">
                  <p className="font-semibold">{step.title}</p>
                  <p className="text-sm text-pc-muted">{step.text}</p>
                </div>
                {step.ok ? <span className="text-sm font-semibold text-pc-success">{o.done}</span> : <ButtonLink href={step.href}>{step.cta}</ButtonLink>}
              </li>
            ))}
          </ol>
        </Card>
      )}

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_352px]">
        <LadderCard ladder={data.ladder} rules={rules} zero={zero} showOpen />
        <NextPayoutCard next={data.next_payout} rules={rules} />
      </div>

      <section className="space-y-4">
        <SectionTitle
          title={o.recent}
          action={
            <a href="/clips" className="text-sm font-semibold uppercase text-pc-primary hover:underline">
              {o.seeAll}
            </a>
          }
        />
        {data.recent_clips.length === 0 ? (
          <EmptyState title={o.noClipsTitle} text={o.noClipsText} />
        ) : (
          <ul className="space-y-3">
            {data.recent_clips.map((c) => (
              <ClipRow key={c.id} clip={c} rules={rules} />
            ))}
          </ul>
        )}
      </section>

      {data.your_campaigns.length > 0 && (
        <section className="space-y-4">
          <SectionTitle
            title={o.yourCampaigns}
            action={
              <a href="/campaigns" className="text-sm font-semibold uppercase text-pc-primary hover:underline">
                {o.allCampaigns}
              </a>
            }
          />
          <Card as="div">
            <ul className="divide-y-2 divide-pc-outline-variant">
              {data.your_campaigns.map((c) => (
                <CampaignRow key={c.id} campaign={c} />
              ))}
            </ul>
          </Card>
        </section>
      )}
    </div>
  );
}
