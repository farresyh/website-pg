"use client";

import Link from "next/link";
import { CampaignCardTile } from "@/components/clip/blocks";
import { Calculator } from "@/components/clip/Calculator";
import { CampaignView } from "@/components/clip/CampaignView";
import { useClip } from "@/components/clip/ClipLocale";
import { ButtonLink, Card, EmptyState, Notice, PageTitle, RateBadge } from "@/components/clip/kit";
import type { CampaignCard, ClipSiteStatus, PublicCampaign } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";
import { localizedPath } from "@/lib/clip/locale-path";

/**
 * ADR-148 2026-12-24 public campaigns addendum (P1–P3): the campaign list and one campaign, for a
 * visitor who is not signed in. The same card and campaign block as the panel; the source links
 * stay behind sign-in.
 */
const WRAP = "mx-auto w-full max-w-6xl px-4 py-10 sm:px-6 sm:py-14";

export function BrowseCampaigns({ campaigns }: { campaigns: CampaignCard[] | undefined }) {
  const { t, locale } = useClip();
  return (
    <div className={`${WRAP} space-y-8`}>
      <PageTitle title={t.site.browse.title} lead={t.site.browse.lead} />
      {campaigns === undefined ? (
        <Notice tone="danger">{t.common.networkError}</Notice>
      ) : campaigns.length === 0 ? (
        <EmptyState title={t.site.campaigns.emptyTitle} text={t.site.campaigns.emptyText} />
      ) : (
        <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
          {campaigns.map((c) => (
            <CampaignCardTile key={c.id} campaign={c} href={localizedPath(locale, `/campaigns/${c.id}`)} />
          ))}
        </div>
      )}
    </div>
  );
}

function BackLink() {
  const { t, locale } = useClip();
  return (
    <Link href={localizedPath(locale, "/campaigns")} className="block w-fit text-sm font-semibold text-pc-primary hover:underline">
      ← {t.site.campaign.back}
    </Link>
  );
}

export function CampaignGone() {
  const { t } = useClip();
  return (
    <div className={`${WRAP} space-y-6`}>
      <BackLink />
      <Notice tone="danger">{t.site.campaign.notFound}</Notice>
    </div>
  );
}

export function PublicCampaignPage({ campaign, status }: { campaign: PublicCampaign | undefined; status: ClipSiteStatus | null }) {
  const { t } = useClip();
  const s = t.site.browse;
  if (!campaign) {
    return (
      <div className={`${WRAP} space-y-6`}>
        <BackLink />
        <Notice tone="danger">{t.common.networkError}</Notice>
      </div>
    );
  }

  const rules = status?.rules ?? null;
  const taking = campaign.status === "open" || campaign.status === "almost_full";
  // Unknown status counts as open: the sign-up page itself says when it is closed.
  const signups = status?.open !== false;
  const join = (
    <>
      {signups && (
        <ButtonLink href="/signup" variant="primary">
          {s.signup}
        </ButtonLink>
      )}
      <ButtonLink href={`/login?next=/campaigns/${campaign.id}`}>{s.login}</ButtonLink>
    </>
  );

  return (
    <div className={`${WRAP} space-y-8`}>
      <BackLink />
      <CampaignView
        campaign={campaign}
        rules={rules}
        actions={taking ? join : null}
        sources={campaign.source_count > 0 && <p className="mt-4 rounded-[6px] bg-pc-low p-3 text-sm font-semibold">{fill(s.sources, { n: campaign.source_count })}</p>}
      />
      {rules && taking && (
        <section className="space-y-4">
          <h2 className="font-pc-display text-2xl font-semibold">{s.calcTitle}</h2>
          <Calculator rules={rules} campaign={campaign} />
        </section>
      )}
      <Card className="p-5 md:p-6">
        <h2 className="font-pc-display text-2xl font-semibold">{taking ? s.joinTitle : t.site.campaigns[campaign.status]}</h2>
        <p className="mt-2 text-pc-muted">{!taking ? t.site.campaign.closedNote : signups ? s.joinText : s.joinPaused}</p>
        {taking && <div className="mt-5 flex flex-wrap gap-3">{join}</div>}
      </Card>

      {/* Sticky, not fixed: it stops above the footer, whose Terms and Privacy links stay visible (decision 18). */}
      {taking && signups && (
        <div className="sticky bottom-0 z-20 -mx-4 flex items-center justify-between gap-3 border-t-2 border-pc-ink bg-pc-page p-3 sm:-mx-6 md:hidden">
          <RateBadge sen={campaign.rate_per_1k_sen} per={t.site.campaigns.per} />
          <ButtonLink href="/signup" variant="primary">
            {s.signup}
          </ButtonLink>
        </div>
      )}
    </div>
  );
}
