"use client";

import { useEffect, useState } from "react";
import { CampaignCardTile } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { EmptyState, Loading, Notice, PageTitle } from "@/components/clip/kit";
import { useClipSession } from "@/components/clip/useClipSession";
import { getCampaigns, type CampaignCard } from "@/lib/clip/api";

/**
 * ADR-148 F7, G1 (FigCraft v2 "04 Campaigns marketplace"): one grid, open campaigns first, then
 * the most budget left. No search, chips, sort or tabs until there are about a dozen campaigns.
 */
export default function ClipCampaignsPage() {
  const { t } = useClip();
  const session = useClipSession();
  const [campaigns, setCampaigns] = useState<CampaignCard[] | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!session) return;
    (async () => {
      try {
        setCampaigns((await getCampaigns(session.token)).campaigns);
      } catch {
        setFailed(true);
      }
    })();
  }, [session]);

  return (
    <div className="space-y-8">
      <PageTitle title={t.nav.campaigns} lead={t.site.campaigns.lead} />
      {failed ? (
        <Notice tone="danger">{t.common.networkError}</Notice>
      ) : campaigns === null ? (
        <Loading label={t.common.loading} />
      ) : campaigns.length === 0 ? (
        <EmptyState title={t.site.campaigns.emptyTitle} text={t.site.campaigns.emptyText} />
      ) : (
        <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
          {campaigns.map((c) => (
            <CampaignCardTile key={c.id} campaign={c} />
          ))}
        </div>
      )}
    </div>
  );
}
