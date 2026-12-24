"use client";

import { useState } from "react";
import { useClip } from "@/components/clip/ClipLocale";
import { Mono, rm } from "@/components/clip/kit";
import type { CampaignCard, ClipRules } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";
import { clipWorthSen } from "@/lib/clip/money";
import { ruleVars } from "@/lib/clip/rules";

/**
 * ADR-148 F8, M7, P2: what a clip could earn. On the landing it uses the panel's default terms and a
 * rate to try; on a campaign's page that campaign's own rate, minimum and cap.
 */
export function Calculator({ rules, campaign }: { rules: ClipRules; campaign?: CampaignCard }) {
  const { t, locale } = useClip();
  const [views, setViews] = useState(25000);
  const [triedSen, setRateSen] = useState(rules.default_rate_sen);
  const rateSen = campaign?.rate_per_1k_sen ?? triedSen;
  const [clips, setClips] = useState(4);
  const minViews = campaign?.min_views ?? rules.default_min_views;
  const maxSen = campaign?.max_per_clip_sen ?? rules.default_max_per_clip_sen;
  const clipSen = clipWorthSen(views, rateSen, minViews, maxSen);
  const limit = views < minViews ? t.landing.calcBelow : maxSen > 0 && clipSen === maxSen ? t.landing.calcCapped : null;
  const vars = ruleVars({ ...rules, default_min_views: minViews, default_max_per_clip_sen: maxSen }, locale);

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
        {!campaign && slider(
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
        <p className="mt-6 text-xs leading-5 opacity-70">{fill(campaign ? t.site.browse.calcNote : t.landing.calcNote, vars)}</p>
      </div>
    </div>
  );
}
