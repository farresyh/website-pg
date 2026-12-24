"use client";

import Link from "next/link";
import { useState } from "react";
import { ClipLimits, DISCLOSURE_HELP, DisclosureFix } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Badge, Button, ButtonLink, Card, Eyebrow, Mono, rm } from "@/components/clip/kit";
import { ClipApiError, submitClip, type CampaignDetail, type ClipRowData, type ClipRules } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 F5, G5 (FigCraft v2 "Submit a clip", frames 3296–5997): inline at the bottom of the
 * campaign page, never a modal. Three required ticks (the disclosure worded for the platform in
 * the link), then the link. The server runs every check; each refusal code has its own message.
 */
export function SubmitClipForm({
  campaign,
  token,
  rules,
  onSubmitted,
}: {
  campaign: CampaignDetail;
  token: string;
  rules: ClipRules | null;
  onSubmitted: (clip: ClipRowData) => void;
}) {
  const { t } = useClip();
  const s = t.site.submit;
  const [ticks, setTicks] = useState([false, false, false]);
  const [link, setLink] = useState("");
  const [state, setState] = useState<"idle" | "checking" | "done">("idle");
  const [error, setError] = useState<{ code: string; message: string } | null>(null);
  const [done, setDone] = useState<ClipRowData | null>(null);

  const tags = campaign.hashtags.join(" ");
  const platform = /youtu\.?be/i.test(link) ? "youtube" : /tiktok/i.test(link) ? "tiktok" : null;
  const tikTokOnly = !campaign.platforms.includes("youtube");
  const open = campaign.status === "open" || campaign.status === "almost_full";
  const ready = ticks.every(Boolean) && link.trim() !== "" && state !== "checking" && open;
  const rate = rm(campaign.rate_per_1k_sen);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!ready) return;
    setState("checking");
    setError(null);
    try {
      const { clip } = await submitClip(token, campaign.id, link.trim());
      setDone(clip);
      setState("done");
      onSubmitted(clip);
    } catch (err) {
      const code = err instanceof ClipApiError ? (err.reason ?? "") : "network";
      const known = (s.errors as Record<string, string>)[code === "not_a_link" && !tikTokOnly ? "not_a_link_any" : code];
      const detail = code === "hashtag_missing" && err instanceof Error ? (err.message.match(/#[\p{L}\p{N}_]+/gu) ?? []).join(" ") : "";
      setError({ code, message: known ? fill(known, { detail: detail || tags }) : err instanceof ClipApiError ? err.message : t.common.networkError });
      setState("idle");
    }
  }

  function reset() {
    setTicks([false, false, false]);
    setLink("");
    setDone(null);
    setState("idle");
  }

  if (state === "done" && done) {
    const review = done.status === "in_review";
    return (
      <Card className="p-5 md:p-6">
        <h2 className="font-pc-display text-2xl font-semibold">{s.doneTitle}</h2>
        <div className="mt-3 flex flex-wrap items-center gap-2">
          <Badge kind={review ? "in_review" : "counting"}>{t.site.clip[review ? "in_review" : "counting"]}</Badge>
          <span className="text-sm text-pc-muted">{!review ? s.doneCounting : done.review_note === "first_clips" ? fill(s.doneReview, { n: rules?.first_clips_reviewed ?? 3 }) : s.doneInReview}</span>
        </div>
        {done.review_note === "disclosure" && <DisclosureFix platform={done.platform} className="mt-3 rounded-[6px] border-2 border-pc-ink bg-pc-low p-3 text-sm" />}
        <Eyebrow className="mt-5">{s.next}</Eyebrow>
        <ul className="mt-2 list-disc space-y-1 pl-5 text-sm">
          <li>{fill(s.next1, { days: rules?.tracking_days ?? 30 })}</li>
          <li>{fill(s.next2, { rate })}</li>
          {(campaign.min_views > 0 || campaign.max_per_clip_sen > 0) && (
            <li>
              <ClipLimits campaign={campaign} />
            </li>
          )}
          <li>{fill(s.next3, { days: rules?.tracking_days ?? 30 })}</li>
        </ul>
        <div className="mt-5 flex flex-wrap gap-3">
          <ButtonLink href="/clips" variant="primary">
            {s.viewClips}
          </ButtonLink>
          <Button variant="text" onClick={reset}>
            {s.another}
          </Button>
        </div>
      </Card>
    );
  }

  const tickLabels = [
    platform === "youtube" ? s.tickYouTube : platform === "tiktok" || tikTokOnly ? s.tickTikTok : `${s.tickTikTok} / ${s.tickYouTube}`,
    fill(platform === "youtube" ? s.tickHashtagYouTube : s.tickHashtag, { tags }),
    s.tickOwn,
  ];
  const whyDisclose = (["tiktok", "youtube"] as const).filter((p) => (platform ? p === platform : p === "tiktok" || !tikTokOnly));

  return (
    <Card className="p-5 md:p-6">
      <form onSubmit={submit} noValidate>
        <h2 className="font-pc-display text-2xl font-semibold">{s.title}</h2>
        <p className="mt-2 font-pc-mono text-sm text-pc-muted">
          {campaign.title} · {rate} / {t.site.campaigns.per}
        </p>
        <ClipLimits campaign={campaign} className="mt-2 text-sm" />
        {!open && <p className="mt-3 text-sm font-semibold text-pc-danger">{t.site.campaign.closedNote}</p>}
        <fieldset className="mt-4 rounded-[8px] border-2 border-pc-ink p-4">
          <legend className="px-1">
            <Eyebrow>{s.tickAll}</Eyebrow>
          </legend>
          {tickLabels.map((label, i) => (
            <div key={i}>
              <label className="mt-2 flex items-start gap-3 text-sm">
                <input
                  type="checkbox"
                  className="mt-0.5 size-5 shrink-0 accent-pc-primary"
                  checked={ticks[i]}
                  onChange={(e) => setTicks((v) => v.map((x, j) => (j === i ? e.target.checked : x)))}
                />
                <span>{label}</span>
              </label>
              {i === 0 &&
                whyDisclose.map((p) => (
                  <p key={p} className="mt-1 pl-8 text-xs text-pc-muted">
                    {p === "tiktok" ? s.whyTikTok : s.whyYouTube}{" "}
                    <a href={DISCLOSURE_HELP[p]} target="_blank" rel="noopener noreferrer" className="font-semibold text-pc-primary underline">
                      {p === "tiktok" ? s.readTikTok : s.readYouTube} ↗
                    </a>
                  </p>
                ))}
            </div>
          ))}
        </fieldset>
        <label className="mt-4 block">
          <span className="sr-only">{s.link}</span>
          <div className={`flex gap-2 rounded-[8px] border-2 bg-pc-card p-1.5 ${error ? "border-pc-danger" : "border-pc-ink"}`}>
            <input
              type="url"
              inputMode="url"
              value={link}
              onChange={(e) => setLink(e.target.value)}
              placeholder={tikTokOnly ? s.placeholderTikTok : s.placeholder}
              aria-invalid={error !== null}
              className="h-11 min-w-0 flex-1 rounded-[6px] bg-transparent px-2 font-pc-body text-sm text-pc-ink placeholder:text-pc-outline focus-visible:outline-2 focus-visible:outline-pc-cyan"
            />
            <button type="submit" disabled={!ready} className="shrink-0 rounded-[6px] border-2 border-pc-ink bg-pc-primary px-5 font-pc-body text-sm font-semibold text-pc-on-primary shadow-pc-2 disabled:border-pc-outline-variant disabled:bg-pc-high disabled:text-pc-muted disabled:shadow-none">
              {state === "checking" ? s.checking : s.submit}
            </button>
          </div>
        </label>
        {error && (
          <p role="alert" className="mt-2 text-sm text-pc-danger">
            ✕ {error.message}
            {error.code === "no_connected_account" || error.code === "reconnect_required" ? (
              <>
                {" "}
                <Link href="/accounts" className="font-semibold underline">
                  {t.site.overview.connect}
                </Link>
              </>
            ) : null}
          </p>
        )}
        <p className="mt-3 text-sm text-pc-muted">{s.helper}</p>
        <Mono className="mt-3 block text-xs text-pc-muted">{s.fine}</Mono>
      </form>
    </Card>
  );
}
