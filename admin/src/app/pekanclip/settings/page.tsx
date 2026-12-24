"use client";

/**
 * ADR-148 decisions 30, 38, 39, C5, W2, W6, W10: PekanClip's panel settings (super admin;
 * the API refuses anyone else). One form: sign-ups, review, payouts.
 */

import { useEffect, useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { SimpleSelect } from "@/components/ui/select";
import { notify } from "@/components/ui/toast";
import { ReportCard } from "@/components/reports/ReportKit";
import { ApiError } from "@/lib/api-client";
import { toSen } from "@/lib/campaigns";
import { useClientSession } from "@/hooks/useClientSession";
import { getPekanClipSettings, savePekanClipSettings, type PekanClipSettings } from "@/lib/pekanclip";

const rmText = (sen: number) => (sen / 100).toFixed(2);

export default function PekanClipSettingsPage() {
  const session = useClientSession();
  const [settings, setSettings] = useState<PekanClipSettings | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!session) return;
    getPekanClipSettings()
      .then(setSettings)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the settings."));
  }, [session]);

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Settings</h1>
        <p className="mt-1 text-sm text-ink-muted">PekanClip&apos;s review, payout and sign-up rules. Changes apply from the next check or payout run.</p>
      </div>
      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {settings === null && !error && <p className="text-sm text-ink-muted">Loading…</p>}
      {settings && <SettingsForm key={JSON.stringify(settings)} settings={settings} onSaved={setSettings} />}
    </div>
  );
}

function SettingsForm({ settings, onSaved }: { settings: PekanClipSettings; onSaved: (s: PekanClipSettings) => void }) {
  const [signups, setSignups] = useState(settings.clipper_signups_open);
  const [youtube, setYoutube] = useState(settings.clip_youtube_open);
  const [firstN, setFirstN] = useState(String(settings.clip_review_first_n));
  const [sample, setSample] = useState(String(settings.clip_review_sample_percent));
  const [earnings, setEarnings] = useState(rmText(settings.clip_review_earnings_sen));
  const [spike, setSpike] = useState(rmText(settings.clip_spike_hold_sen));
  const [likePass, setLikePass] = useState((settings.clip_spike_like_pass_bp / 100).toFixed(2));
  const [minMy, setMinMy] = useState(rmText(settings.clip_payout_min_my_sen));
  const [minForeign, setMinForeign] = useState(rmText(settings.clip_payout_min_foreign_sen));
  const [ttFee, setTtFee] = useState(rmText(settings.clip_tt_fee_sen));
  const [envelope, setEnvelope] = useState(settings.clip_payout_envelope_id === null ? "" : String(settings.clip_payout_envelope_id));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function save(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      onSaved(await savePekanClipSettings({
        clipper_signups_open: signups,
        clip_youtube_open: youtube,
        clip_review_first_n: Number(firstN),
        clip_review_sample_percent: Number(sample),
        clip_review_earnings_sen: toSen(earnings) ?? 0,
        clip_spike_hold_sen: toSen(spike) ?? 0,
        clip_spike_like_pass_bp: Math.round(Number(likePass) * 100),
        clip_payout_min_my_sen: toSen(minMy) ?? 0,
        clip_payout_min_foreign_sen: toSen(minForeign) ?? 0,
        clip_tt_fee_sen: toSen(ttFee) ?? 0,
        clip_payout_envelope_id: envelope === "" ? null : Number(envelope),
      }));
      notify.success("PekanClip settings saved");
    } catch (err) {
      const errors = err instanceof ApiError ? (err.payload?.errors as Record<string, string[]> | undefined) : undefined;
      setError(errors ? Object.values(errors).flat().join(" ") : err instanceof ApiError ? err.message : "Could not save the settings.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={save} className="space-y-6">
      <ReportCard title="Sign-ups" subtitle="While closed, the PekanClip site takes no new clippers. Existing clippers keep working.">
        <div className="flex items-center gap-3 text-sm text-ink">
          <Switch checked={signups} onChange={setSignups} ariaLabel="Open sign-ups" />
          <span>{signups ? "Open" : "Closed"}</span>
        </div>
      </ReportCard>

      <ReportCard title="YouTube Shorts" subtitle="Turn on only after Google's verification and YouTube's API audit pass. While off, only clippers marked Test can connect a channel and submit Shorts; clips already submitted keep counting.">
        <div className="flex items-center gap-3 text-sm text-ink">
          <Switch checked={youtube} onChange={setYoutube} ariaLabel="Open YouTube Shorts to every clipper" />
          <span>{youtube ? "Open to every clipper" : "Test clippers only"}</span>
        </div>
      </ReportCard>

      <ReportCard title="Review" subtitle="Each clipper's first clips are always reviewed, then a random share. A clip is also reviewed once past the earnings amount, and held when one check would credit more than the spike amount, unless its likes per view (TikTok) reach the pass rate.">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <div>
            <Label htmlFor="cr-first">First clips reviewed (per clipper)</Label>
            <Input id="cr-first" inputMode="numeric" value={firstN} onChange={(e) => setFirstN(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cr-sample">Then sample (%)</Label>
            <Input id="cr-sample" inputMode="numeric" value={sample} onChange={(e) => setSample(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cr-earnings">Review once past (RM)</Label>
            <Input id="cr-earnings" inputMode="decimal" value={earnings} onChange={(e) => setEarnings(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cr-spike">Hold if one check credits over (RM)</Label>
            <Input id="cr-spike" inputMode="decimal" value={spike} onChange={(e) => setSpike(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cr-like-pass">…unless likes per view reach (%)</Label>
            <Input id="cr-like-pass" inputMode="decimal" value={likePass} onChange={(e) => setLikePass(e.target.value)} required />
          </div>
        </div>
      </ReportCard>

      <ReportCard title="Payouts" subtitle="Tickets open on the 1st for each clipper over the minimum of their bank's country. A clipper paid abroad bears the TT fee; it must be below the foreign minimum. Payouts are recorded as an Advertising expense of the envelope below.">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <div>
            <Label htmlFor="cp-min-my">Minimum, Malaysian bank (RM)</Label>
            <Input id="cp-min-my" inputMode="decimal" value={minMy} onChange={(e) => setMinMy(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cp-min-foreign">Minimum, bank abroad (RM)</Label>
            <Input id="cp-min-foreign" inputMode="decimal" value={minForeign} onChange={(e) => setMinForeign(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cp-tt">TT fee (RM)</Label>
            <Input id="cp-tt" inputMode="decimal" value={ttFee} onChange={(e) => setTtFee(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="cp-envelope">Pays from envelope</Label>
            <SimpleSelect
              id="cp-envelope"
              value={envelope}
              onChange={setEnvelope}
              options={[{ value: "", label: "Not set: payouts can't be recorded" }, ...settings.envelopes.map((e) => ({ value: String(e.id), label: e.name }))]}
            />
          </div>
        </div>
      </ReportCard>

      {error && <p className="text-sm text-danger-ink">{error}</p>}
      <Button type="submit" disabled={busy}>{busy ? "Saving…" : "Save settings"}</Button>
    </form>
  );
}
