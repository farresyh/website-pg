"use client";

/**
 * ADR-141 decisions 13 and 18: Night Market's kill switch and the numbers
 * every card price comes from. The backend stores the cut as permille of a
 * package's markup and the floor as basis points of cost; this form shows
 * both as percentages and the amounts in RM. Saving needs MFA step-up.
 * Which owned brands run it is each brand's own switch (item 187 PR 3b).
 */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { updateNightMarketPolicy, type PlatformSettings } from "@/lib/settings";

const CARD = "rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]";
const HELP = "mt-1 text-theme-xs text-gray-500 dark:text-gray-400";

const pct = (permille: number) => String(permille / 10);
const rm = (sen: number) => (sen / 100).toFixed(2);

export default function NightMarketSection({ platform, onSaved }: { platform: PlatformSettings; onSaved: () => void }) {
  const [enabled, setEnabled] = useState(platform.night_market_enabled);
  const [minCut, setMinCut] = useState(pct(platform.night_market_min_cut_permille));
  const [maxCut, setMaxCut] = useState(pct(platform.night_market_max_cut_permille));
  const [comboMaxCut, setComboMaxCut] = useState(pct(platform.night_market_combo_max_cut_permille));
  const [minProfit, setMinProfit] = useState(String(platform.night_market_min_profit_bps / 100));
  const [minSaving, setMinSaving] = useState(rm(platform.night_market_min_saving_sen));
  const [alertSaving, setAlertSaving] = useState(rm(platform.night_market_alert_saving_sen));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function handleSave() {
    setError(null);
    const permille = (v: string) => Math.round(Number(v) * 10);
    const sen = (v: string) => Math.round(Number(v) * 100);
    const values = {
      night_market_enabled: enabled,
      night_market_min_cut_permille: permille(minCut),
      night_market_max_cut_permille: permille(maxCut),
      night_market_combo_max_cut_permille: permille(comboMaxCut),
      night_market_min_profit_bps: Math.round(Number(minProfit) * 100),
      night_market_min_saving_sen: sen(minSaving),
      night_market_alert_saving_sen: sen(alertSaving),
    };

    if (Object.values(values).some((v) => typeof v === "number" && (!Number.isFinite(v) || v < 0))) {
      setError("Every field needs a number of zero or more.");
      return;
    }
    if (values.night_market_min_cut_permille > values.night_market_max_cut_permille || values.night_market_max_cut_permille > 1000) {
      setError("The cut range must run from the lower to the higher percentage, up to 100%.");
      return;
    }
    if (values.night_market_combo_max_cut_permille < values.night_market_min_cut_permille || values.night_market_combo_max_cut_permille > 1000) {
      setError("The combo maximum cannot be below the lowest cut.");
      return;
    }
    if (values.night_market_min_profit_bps < 1) {
      setError("Keep a minimum profit above 0%: a card never sells at cost.");
      return;
    }

    setSaving(true);
    try {
      await updateNightMarketPolicy(values);
      notify.success("Night Market settings saved");
      onSaved();
    } catch (err) {
      notify.error("Could not save the settings", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="space-y-5">
      {error && (
        <p className="rounded-lg bg-error-50 px-3 py-2 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>
      )}

      <div className={CARD}>
        <div className="mb-4 flex items-start justify-between gap-4">
          <div>
            <h3 className="mb-1 text-sm font-semibold text-gray-800 dark:text-white/90">Night Market</h3>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              Every Friday 8 pm to Sunday 11:59 pm, a verified customer of an owned brand gets four cards that cut part of a
              package&apos;s markup. Turning this off stops new card checkouts at once; cards already paid for still deliver.
            </p>
          </div>
          <Switch checked={enabled} onChange={setEnabled} ariaLabel="Night Market" />
        </div>

        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <div>
            <Label htmlFor="nm_min_cut">Lowest cut (% of markup)</Label>
            <Input id="nm_min_cut" inputMode="decimal" value={minCut} onChange={(e) => setMinCut(e.target.value)} />
          </div>
          <div>
            <Label htmlFor="nm_max_cut">Highest cut (% of markup)</Label>
            <Input id="nm_max_cut" inputMode="decimal" value={maxCut} onChange={(e) => setMaxCut(e.target.value)} />
          </div>
          <div>
            <Label htmlFor="nm_combo_max_cut">Highest cut on a combo (%)</Label>
            <Input id="nm_combo_max_cut" inputMode="decimal" value={comboMaxCut} onChange={(e) => setComboMaxCut(e.target.value)} />
          </div>
        </div>
        <p className={HELP}>Each card gets a cut in this range. A customer with no delivered order yet only gets the lower half.</p>

        <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
          <div>
            <Label htmlFor="nm_min_profit">Minimum profit (% of cost)</Label>
            <Input id="nm_min_profit" inputMode="decimal" value={minProfit} onChange={(e) => setMinProfit(e.target.value)} />
            <p className={HELP}>No card price goes below cost plus this, whatever the cut.</p>
          </div>
          <div>
            <Label htmlFor="nm_min_saving">Minimum saving (RM)</Label>
            <Input id="nm_min_saving" inputMode="decimal" value={minSaving} onChange={(e) => setMinSaving(e.target.value)} />
            <p className={HELP}>A package that would save less than this is never put on a card.</p>
          </div>
          <div>
            <Label htmlFor="nm_alert_saving">Weekly alert above (RM)</Label>
            <Input id="nm_alert_saving" inputMode="decimal" value={alertSaving} onChange={(e) => setAlertSaving(e.target.value)} />
            <p className={HELP}>You get an email when a week&apos;s total saving passes this. It never stops sales.</p>
          </div>
        </div>

        <div className="mt-4 flex justify-end">
          <Button type="button" onClick={handleSave} disabled={saving}>
            {saving ? "Saving…" : "Save"}
          </Button>
        </div>
      </div>
    </div>
  );
}
