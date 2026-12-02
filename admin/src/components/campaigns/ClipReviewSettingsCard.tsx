"use client";

/** ADR-148 decision 30 (a), (d): which PekanClip clips an admin reviews. Panel settings. */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { notify } from "@/components/ui/toast";
import { ReportCard } from "@/components/reports/ReportKit";
import { ApiError } from "@/lib/api-client";
import { saveCampaignSettings, toSen, type CampaignSettings } from "@/lib/campaigns";

export default function ClipReviewSettingsCard({ settings, onSaved }: { settings: CampaignSettings; onSaved: (s: CampaignSettings) => void }) {
  const [firstN, setFirstN] = useState(String(settings.clip_review_first_n));
  const [sample, setSample] = useState(String(settings.clip_review_sample_percent));
  const [earnings, setEarnings] = useState((settings.clip_review_earnings_sen / 100).toFixed(2));
  const [spike, setSpike] = useState((settings.clip_spike_hold_sen / 100).toFixed(2));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function save(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      onSaved(await saveCampaignSettings({
        clip_review_first_n: Number(firstN),
        clip_review_sample_percent: Number(sample),
        clip_review_earnings_sen: toSen(earnings) ?? 0,
        clip_spike_hold_sen: toSen(spike) ?? 0,
      }));
      notify.success("Clip review settings saved");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not save the settings.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <ReportCard title="PekanClip review" subtitle="Each clipper's first clips are always reviewed, then a random share. A clip is also reviewed once past the earnings amount, and held when one check would credit more than the spike amount.">
      <form onSubmit={save} className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-[repeat(4,minmax(0,1fr))_auto] xl:items-end">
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
        <Button type="submit" disabled={busy}>
          {busy ? "Saving…" : "Save"}
        </Button>
      </form>
      {error && <p className="mt-3 text-sm text-danger-ink">{error}</p>}
    </ReportCard>
  );
}
