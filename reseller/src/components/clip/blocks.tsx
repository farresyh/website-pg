"use client";

import Link from "next/link";
import { useClip } from "@/components/clip/ClipLocale";
import {
  Badge,
  BudgetBar,
  ButtonLink,
  Card,
  Eyebrow,
  Mono,
  PlatformChip,
  RateBadge,
  rm,
  views,
  type BadgeKind,
} from "@/components/clip/kit";
import type {
  CampaignCard as CampaignCardData,
  ClipRowData,
  ClipRules,
  Ladder,
  NextPayout,
} from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 PR 8: the blocks Overview, Earnings, Campaigns and My clips share (FigCraft v2
 * "Components v2"). Every figure arrives computed from the server (F3, G2); these only render.
 */

const MONTHS: Record<string, string[]> = {
  en: [
    "Jan",
    "Feb",
    "Mar",
    "Apr",
    "May",
    "Jun",
    "Jul",
    "Aug",
    "Sep",
    "Oct",
    "Nov",
    "Dec",
  ],
  ms: [
    "Jan",
    "Feb",
    "Mac",
    "Apr",
    "Mei",
    "Jun",
    "Jul",
    "Ogo",
    "Sep",
    "Okt",
    "Nov",
    "Dis",
  ],
  id: [
    "Jan",
    "Feb",
    "Mar",
    "Apr",
    "Mei",
    "Jun",
    "Jul",
    "Agu",
    "Sep",
    "Okt",
    "Nov",
    "Des",
  ],
};

/** "2027-01" -> "Jan 2027" in the clipper's language. */
export function monthLabel(period: string, locale: string): string {
  const [y, m] = period.split("-").map(Number);
  return `${(MONTHS[locale] ?? MONTHS.en)[(m ?? 1) - 1]} ${y}`;
}

/** An ISO time as "20 Nov" (Malaysia). */
export function shortDate(
  iso: string | null | undefined,
  locale: string,
): string {
  if (!iso) return "—";
  const d = new Date(iso);
  const day = Number(
    new Intl.DateTimeFormat("en-MY", {
      day: "numeric",
      timeZone: "Asia/Kuala_Lumpur",
    }).format(d),
  );
  const month = Number(
    new Intl.DateTimeFormat("en-MY", {
      month: "numeric",
      timeZone: "Asia/Kuala_Lumpur",
    }).format(d),
  );
  return `${day} ${(MONTHS[locale] ?? MONTHS.en)[month - 1]}`;
}

/** F3: In review → Ready for payout → In payout → Paid; Ready can be negative (owed). */
export function LadderCard({
  ladder,
  rules,
  zero = false,
  showOpen = false,
}: {
  ladder: Ladder;
  rules: ClipRules | null;
  zero?: boolean;
  showOpen?: boolean;
}) {
  const { t } = useClip();
  const l = t.site.ladder;
  const window = rules
    ? { first: rules.payout_first_day, last: rules.payout_last_day }
    : { first: "", last: "" };
  const stages: {
    kind: BadgeKind;
    badge: string;
    amount: number;
    hint: string;
    extra?: React.ReactNode;
  }[] = [
    {
      kind: "in_review",
      badge: l.inReview,
      amount: ladder.in_review_sen,
      hint: l.inReviewHint,
    },
    {
      kind: "ready",
      badge: l.ready,
      amount: ladder.ready_sen,
      hint: fill(l.readyHint, window),
      extra:
        ladder.ready_sen < 0 ? (
          <p className="mt-1 text-xs text-pc-danger">{l.owed}</p>
        ) : ladder.still_counting_sen > 0 ? (
          <p className="mt-1 text-xs text-pc-teal">
            {fill(l.stillCounting, { amount: rm(ladder.still_counting_sen) })}
          </p>
        ) : null,
    },
    {
      kind: "in_payout",
      badge: l.inPayout,
      amount: ladder.in_payout_sen,
      hint: l.inPayoutHint,
    },
    { kind: "paid", badge: l.paid, amount: ladder.paid_sen, hint: l.paidHint },
  ];

  return (
    <Card className="p-5 md:p-6">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h2 className="font-pc-display text-xl font-semibold">
            {zero ? l.howTitle : l.title}
          </h2>
          <p className="mt-1 text-sm text-pc-muted">{l.lead}</p>
        </div>
        {showOpen && (
          <Link
            href="/earnings"
            className="text-sm font-semibold text-pc-primary hover:underline"
          >
            {l.open}
          </Link>
        )}
      </div>
      <ol className="mt-4 grid gap-4 rounded-[8px] bg-pc-low p-4 sm:grid-cols-2 lg:grid-cols-4">
        {stages.map((s, i) => (
          <li key={s.kind} className="relative min-w-0">
            <Badge kind={s.kind}>{s.badge}</Badge>
            <p
              className={`mt-2 font-pc-mono text-xl font-bold ${s.amount < 0 ? "text-pc-danger" : "text-pc-ink"}`}
            >
              {rm(s.amount)}
            </p>
            <p className="mt-1 text-xs text-pc-muted">{s.hint}</p>
            {s.extra}
            {i < stages.length - 1 && (
              <span
                aria-hidden
                className="absolute -right-3 top-1 hidden text-pc-muted lg:block"
              >
                →
              </span>
            )}
          </li>
        ))}
      </ol>
      {rules && (
        <p className="mt-3 text-sm text-pc-muted">
          {fill(l.note, { days: rules.tracking_days })}
        </p>
      )}
    </Card>
  );
}

/** The next payout: amount, window, the minimum bar and the method (G2; abroad shows the TT fee). */
export function NextPayoutCard({
  next,
  rules,
}: {
  next: NextPayout;
  rules: ClipRules | null;
}) {
  const { locale, t } = useClip();
  const o = t.site.overview;
  const abroad =
    next.method !== null &&
    next.method.bank_country !== null &&
    next.method.bank_country !== "MY";
  const vars = {
    first: rules?.payout_first_day ?? "",
    last: rules?.payout_last_day ?? "",
    month: monthLabel(next.period, locale),
    fee: rm(next.transfer_fee_sen),
  };
  const reached = next.amount_sen >= next.min_sen;
  const fillPct =
    next.min_sen > 0
      ? Math.min(100, Math.round((next.amount_sen / next.min_sen) * 100))
      : 100;

  return (
    <Card raised className="flex flex-col p-5 md:p-6">
      <Eyebrow>{o.nextPayout}</Eyebrow>
      <p className="mt-2 font-pc-mono text-[32px] font-bold leading-none md:text-[40px]">
        {rm(next.amount_sen)}
      </p>
      <p className="mt-3 text-sm text-pc-muted">
        {fill(abroad ? o.goesOutAbroad : o.goesOut, vars)}
      </p>
      <div className="mt-4 h-3 overflow-hidden rounded-[4px] border-2 border-pc-ink bg-pc-container">
        <div className="h-full bg-pc-cyan" style={{ width: `${fillPct}%` }} />
      </div>
      <p
        className={`mt-2 font-pc-mono text-sm ${reached ? "text-pc-teal" : "text-pc-muted"}`}
      >
        {reached
          ? `✓ ${fill(o.aboveMin, { amount: rm(next.min_sen) })}`
          : fill(o.belowMin, {
              amount: rm(next.min_sen - next.amount_sen),
              min: rm(next.min_sen),
            })}
      </p>
      <div className="mt-auto pt-4">
        <div className="flex items-center justify-between gap-3 border-t-2 border-pc-outline-variant pt-4">
          <p className="min-w-0 font-pc-mono text-sm">
            {next.method
              ? `${next.method.bank_name} · ${next.method.bank_account_no ?? ""}`
              : o.noBank}
          </p>
          <Link
            href="/earnings#payout-details"
            className="shrink-0 text-sm font-semibold text-pc-primary hover:underline"
          >
            {next.method ? o.change : o.addBank}
          </Link>
        </div>
      </div>
    </Card>
  );
}

const CLIP_BADGE: Record<ClipRowData["status"], BadgeKind> = {
  counting: "counting",
  in_review: "in_review",
  held: "held",
  final: "final",
  rejected: "rejected",
  unavailable: "unavailable",
};

/** A campaign's minimum views and cap per clip, in words; nothing when it has neither. */
export function ClipLimits({ campaign, className }: { campaign: CampaignCardData; className?: string }) {
  const { t } = useClip();
  const c = t.site.campaign;
  const text = [
    campaign.min_views > 0 && fill(c.minRule, { n: views(campaign.min_views) }),
    campaign.max_per_clip_sen > 0 && fill(c.maxRule, { amount: rm(campaign.max_per_clip_sen) }),
  ].filter(Boolean).join(" ");
  return text ? <p className={className}>{text}</p> : null;
}

/** Where each platform says what its disclosure setting does and how to turn it on after posting. */
export const DISCLOSURE_HELP = {
  tiktok: "https://www.tiktok.com/support/faq_detail?id=7636670088170904085",
  youtube: "https://support.google.com/youtube/answer/154235",
};

/** Y24, Y26: the disclosure setting looks off (YouTube says so, or a reviewer asked); it can still be turned on. */
export function DisclosureFix({ platform, className }: { platform: string; className?: string }) {
  const { t } = useClip();
  return (
    <p className={className}>
      {platform === "tiktok" ? t.site.clip.disclosureOffTikTok : t.site.clip.disclosureOff}{" "}
      <a href={platform === "tiktok" ? DISCLOSURE_HELP.tiktok : DISCLOSURE_HELP.youtube} target="_blank" rel="noopener noreferrer" className="font-semibold text-pc-primary underline">
        {t.site.clip.disclosureHow} ↗
      </a>
    </p>
  );
}

/**
 * F4: a clip as a row, or a compact card where its container is narrow (mobile, or the campaign
 * page's "Your clips here" column): a container query, not the screen width. Views can be "—" (C7).
 */
export function ClipRow({
  clip,
  rules,
}: {
  clip: ClipRowData;
  rules: ClipRules | null;
}) {
  const { locale, t } = useClip();
  const c = t.site.clip;
  const meta =
    clip.status === "counting" && clip.counting_day
      ? fill(c.day, { n: clip.counting_day, total: rules?.tracking_days ?? 30 })
      : clip.status === "in_review" && clip.counting_day
        ? fill(c.day, {
            n: clip.counting_day,
            total: rules?.tracking_days ?? 30,
          })
        : clip.status === "held"
          ? c.heldMeta
          : clip.status === "unavailable" && clip.unavailable_day
            ? fill(c.goneOnDay, { n: clip.unavailable_day })
            : null;
  // M7: RM0.00 below the minimum, or an amount that stopped, says why.
  const live = ["counting", "in_review", "final"].includes(clip.status);
  const limit =
    live && clip.counted_views !== null && clip.counted_views < clip.min_views
      ? fill(c.toMinimum, { n: views(clip.counted_views), min: views(clip.min_views) })
      : live && clip.max_per_clip_sen > 0 && clip.earned_sen >= clip.max_per_clip_sen
        ? fill(c.capReached, { amount: rm(clip.max_per_clip_sen) })
        : null;

  return (
    <li className="@container">
      <div className="grid grid-cols-[auto_1fr] items-center gap-4 px-3 py-3 @2xl:grid-cols-[auto_minmax(0,1fr)_120px_120px_130px] @2xl:px-4">
        <span
          aria-hidden
          className="relative aspect-[4/3] w-16 overflow-hidden rounded-[4px] border-2 border-pc-ink bg-pc-on-fixed @2xl:w-20"
        >
          {clip.campaign.cover_image_url && (
            // eslint-disable-next-line @next/next/no-img-element -- the campaign's admin-set cover URL
            <img src={clip.campaign.cover_image_url} alt="" className="absolute inset-0 size-full object-cover" />
          )}
        </span>
        <div className="min-w-0">
          <p className="truncate font-semibold">{clip.campaign.title ?? "—"}</p>
          <div className="mt-1 flex flex-wrap items-center gap-2 font-pc-mono text-xs text-pc-muted">
            <PlatformChip platform={clip.platform} />
            <span>
              {fill(c.submitted, {
                date: shortDate(clip.submitted_at, locale),
              })}
            </span>
            {meta && <span>· {meta}</span>}
          </div>
          {limit && <p className="mt-1 text-xs font-semibold">{limit}</p>}
          {clip.review_note === "disclosure" && <DisclosureFix platform={clip.platform} className="mt-1 text-xs" />}
          {clip.status === "rejected" && clip.status_reason && (
            <p className="mt-1 text-xs text-pc-danger">{clip.status_reason}</p>
          )}
          <div className="mt-2 flex flex-wrap items-center gap-3 @2xl:hidden">
            <Badge kind={CLIP_BADGE[clip.status]}>{c[clip.status]}</Badge>
            <Mono className="text-sm">{views(clip.counted_views)}</Mono>
            <Mono className="text-sm font-bold">{rm(clip.earned_sen)}</Mono>
          </div>
        </div>
        <div className="hidden @2xl:block">
          <Eyebrow>{c.views}</Eyebrow>
          <Mono className="text-lg font-bold">{views(clip.counted_views)}</Mono>
        </div>
        <div className="hidden @2xl:block">
          <Eyebrow>{c.earning}</Eyebrow>
          <Mono className="text-lg font-bold">{rm(clip.earned_sen)}</Mono>
        </div>
        <div className="hidden flex-col items-start gap-1 @2xl:flex">
          <Badge kind={CLIP_BADGE[clip.status]}>{c[clip.status]}</Badge>
          {clip.video_url && (
            <a
              href={clip.video_url}
              target="_blank"
              rel="noopener noreferrer"
              className="text-xs font-semibold text-pc-primary hover:underline"
            >
              {c.open} ↗
            </a>
          )}
        </div>
      </div>
    </li>
  );
}

/** Clip rows in one light container with dividers (visual refine: no shadow per row). */
export function ClipList({ children }: { children: React.ReactNode }) {
  return <ul className="divide-y divide-pc-outline-variant overflow-hidden rounded-[8px] border border-pc-outline-variant bg-pc-card">{children}</ul>;
}

/** F7: a campaign's status word. */
export function CampaignStatusBadge({
  status,
}: {
  status: CampaignCardData["status"];
}) {
  const { t } = useClip();
  return <Badge kind={status}>{t.site.campaigns[status]}</Badge>;
}

/** A marketplace card (FigCraft "Campaign Card"): art, KOL, title, platforms, budget bar, View brief. */
export function CampaignCardTile({ campaign, href }: { campaign: CampaignCardData; href?: string }) {
  const { t } = useClip();
  const s = t.site.campaigns;
  return (
    <Card raised as="article" className="flex flex-col overflow-hidden">
      <div className="relative aspect-[4/3] border-b-2 border-pc-ink bg-pc-on-fixed">
        {campaign.cover_image_url && (
          // eslint-disable-next-line @next/next/no-img-element -- an admin-set cover URL
          <img
            src={campaign.cover_image_url}
            alt=""
            className="absolute inset-0 size-full object-cover"
          />
        )}
        <span
          aria-hidden
          className="absolute left-3 top-3 size-5 border-l-[3px] border-t-[3px] border-pc-cyan"
        />
        <span
          aria-hidden
          className="absolute right-3 top-3 size-5 border-r-[3px] border-t-[3px] border-pc-cyan"
        />
        <span
          aria-hidden
          className="absolute bottom-3 left-3 size-5 border-b-[3px] border-l-[3px] border-pc-cyan"
        />
        <span
          aria-hidden
          className="absolute bottom-3 right-3 size-5 border-b-[3px] border-r-[3px] border-pc-cyan"
        />
        <div className="absolute left-5 top-5">
          <CampaignStatusBadge status={campaign.status} />
        </div>
        <div className="absolute bottom-5 left-5">
          <RateBadge sen={campaign.rate_per_1k_sen} per={s.per} />
        </div>
      </div>
      <div className="flex flex-1 flex-col gap-3 p-4">
        <p className="text-sm font-semibold text-pc-muted">
          {campaign.kol_name}
        </p>
        <h3 className="font-pc-display text-lg font-semibold leading-snug">
          {campaign.title}
        </h3>
        <div className="flex flex-wrap gap-2">
          {campaign.platforms.map((p) => (
            <PlatformChip key={p} platform={p} />
          ))}
        </div>
        <BudgetBar
          usedPercent={campaign.budget_used_percent}
          leftSen={campaign.budget_left_sen}
          usedLabel={s.claimed}
          leftLabel={s.left}
        />
        {campaign.your_clips ? (
          <p className="font-pc-mono text-xs text-pc-muted">
            {fill(s.yourClips, { n: campaign.your_clips })}
          </p>
        ) : null}
        <ButtonLink
          href={href ?? `/campaigns/${campaign.id}`}
          className="mt-auto w-full"
        >
          {s.viewBrief}
        </ButtonLink>
      </div>
    </Card>
  );
}

/** "Your campaigns" row on Overview: title, KOL, clips, rate, budget bar, status, View campaign. */
export function CampaignRow({ campaign }: { campaign: CampaignCardData }) {
  const { t } = useClip();
  const s = t.site.campaigns;
  return (
    <li className="grid gap-3 p-4 md:grid-cols-[minmax(0,1fr)_auto_200px_auto_auto] md:items-center">
      <div className="min-w-0">
        <p className="font-semibold">{campaign.title}</p>
        <p className="font-pc-mono text-xs text-pc-muted">
          {campaign.kol_name}
          {campaign.your_clips
            ? ` · ${fill(s.yourClips, { n: campaign.your_clips })}`
            : ""}
        </p>
      </div>
      {/* The wrappers keep the badges at their own width: a bare grid item stretches on a phone. */}
      <div>
        <RateBadge sen={campaign.rate_per_1k_sen} per={s.per} />
      </div>
      <BudgetBar
        usedPercent={campaign.budget_used_percent}
        leftSen={campaign.budget_left_sen}
        usedLabel={s.claimed}
        leftLabel={s.left}
      />
      <div>
        <CampaignStatusBadge status={campaign.status} />
      </div>
      <ButtonLink href={`/campaigns/${campaign.id}`}>
        {s.viewCampaign}
      </ButtonLink>
    </li>
  );
}
