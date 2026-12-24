"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { ClipList, ClipRow } from "@/components/clip/blocks";
import { CampaignView } from "@/components/clip/CampaignView";
import { useClip } from "@/components/clip/ClipLocale";
import { Button, buttonClass, Card, EmptyState, Loading, Notice, RateBadge } from "@/components/clip/kit";
import { SubmitClipForm } from "@/components/clip/SubmitClipForm";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { ClipApiError, getCampaign, type CampaignDetail, type ClipRowData } from "@/lib/clip/api";

/**
 * ADR-148 F2, F5, G1, G5 (FigCraft v2 "04 Campaign details"): no Join. CampaignView's facts and
 * brief, then the inline submit form with "Your clips here". On mobile a sticky bar replaces the bottom nav.
 */
export default function ClipCampaignPage() {
  const { t } = useClip();
  const c = t.site.campaign;
  const params = useParams<{ id: string }>();
  const session = useClipSession();
  const rules = useClipRules();
  const [data, setData] = useState<{ campaign: CampaignDetail; your_clips: ClipRowData[] } | null>(null);
  const [state, setState] = useState<"loading" | "missing" | "failed" | "ok">("loading");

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
  const toForm = () => document.getElementById("submit")?.scrollIntoView({ behavior: "smooth" });

  return (
    <div className="space-y-8 pb-16 lg:pb-0">
      <Link href="/campaigns" className="block w-fit text-sm font-semibold text-pc-primary hover:underline">
        ← {c.back}
      </Link>

      <CampaignView
        campaign={campaign}
        rules={rules}
        actions={
          <>
            <Button variant="primary" onClick={toForm} disabled={campaign.status === "budget_full" || campaign.status === "closed"}>
              {t.site.submit.title}
            </Button>
            {campaign.source_links[0] && (
              <a href={campaign.source_links[0]} target="_blank" rel="noopener noreferrer" className={buttonClass("outline")}>
                {c.sources}
              </a>
            )}
          </>
        }
        sources={
          campaign.source_links.length > 1 && (
            <ul className="mt-4 space-y-1 text-sm">
              {campaign.source_links.map((href) => (
                <li key={href}>
                  <a href={href} target="_blank" rel="noopener noreferrer" className="break-all text-pc-primary underline">
                    {href}
                  </a>
                </li>
              ))}
            </ul>
          )
        }
      />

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
