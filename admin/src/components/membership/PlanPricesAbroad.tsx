"use client";

/**
 * ADR-154 2026-12-15 PR 5 addendum, points 9–10: one plan's fee and quota in
 * each foreign currency, set by the founder (never converted from MYR). A
 * plan with no price in a currency is not offered in that region.
 */

import { useEffect, useState } from "react";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Button } from "@/components/ui/button";
import { updateMembershipPlanPrice, type MembershipPlan } from "@/lib/membership";
import { listReportRegions, type ReportRegion } from "@/lib/reports";

/**
 * Decision 20 (Q30): a fee buying more quota than Malaysia's does is a
 * cheaper plan abroad; warned, not refused (the founder may mean it).
 */
function belowMalaysiaRatio(plan: MembershipPlan, feeMinor: number, quotaMinor: number): boolean {
  return feeMinor > 0 && quotaMinor > 0 && plan.fee_sen > 0 && feeMinor / quotaMinor < plan.fee_sen / plan.quota_sen;
}

function PriceRow({ plan, region, onSaved }: { plan: MembershipPlan; region: ReportRegion; onSaved: () => void }) {
  const { currency, label, exponent } = region;
  const scale = 10 ** exponent;
  const toMajor = (minor: number | undefined) => (minor === undefined ? "" : String(minor / scale));
  const current = plan.prices?.find((p) => p.currency === currency);
  const [fee, setFee] = useState(toMajor(current?.fee_minor));
  const [quota, setQuota] = useState(toMajor(current?.quota_minor));
  const [saving, setSaving] = useState(false);
  const id = `${currency}-${plan.id}`;
  const lowRatio = belowMalaysiaRatio(plan, Math.round(parseFloat(fee) * scale), Math.round(parseFloat(quota) * scale));

  async function save() {
    const feeMinor = Math.round(parseFloat(fee) * scale);
    const quotaMinor = Math.round(parseFloat(quota) * scale);
    if (!Number.isFinite(feeMinor) || feeMinor < 1 || !Number.isFinite(quotaMinor) || quotaMinor < 0) {
      notify.stickyError(`Could not save the ${currency} price`, "Enter a fee above zero and a quota of zero or more.");
      return;
    }
    setSaving(true);
    try {
      await updateMembershipPlanPrice(plan.id, currency, { fee_minor: feeMinor, quota_minor: quotaMinor });
      notify.success(`${label} price saved`);
      onSaved();
    } catch (err) {
      notify.stickyError(`Could not save the ${currency} price`, err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div>
      <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
        <div>
          <Label htmlFor={`fee-${id}`}>{label}: monthly fee ({currency})</Label>
          <Input id={`fee-${id}`} value={fee} onChange={(e) => setFee(e.target.value)} placeholder="Not offered" />
        </div>
        <div>
          <Label htmlFor={`quota-${id}`}>Monthly quota ({currency})</Label>
          <Input id={`quota-${id}`} value={quota} onChange={(e) => setQuota(e.target.value)} placeholder="Not offered" />
        </div>
        <Button type="button" variant="outlined" size="small" onClick={save} disabled={saving}>
          {saving ? "Saving…" : `Save ${currency}`}
        </Button>
      </div>
      {lowRatio && (
        <p className="mt-1 text-theme-xs text-warning-ink">
          This fee buys more quota than the Malaysian plan does, so the plan is cheaper in {label}.
        </p>
      )}
    </div>
  );
}

export default function PlanPricesAbroad({ plan, onSaved }: { plan: MembershipPlan; onSaved: () => void }) {
  // The regions come from the backend's Region enum, so a new one appears here by itself.
  const [abroad, setAbroad] = useState<ReportRegion[]>([]);
  useEffect(() => {
    listReportRegions()
      .then((regions) => setAbroad(regions.filter((r) => r.currency !== "MYR")))
      .catch(() => notify.stickyError("Could not load the regions", "Reload the page to set prices abroad."));
  }, []);

  return (
    <div className="mt-4 space-y-3 border-t border-border pt-4">
      <p className="text-theme-xs font-medium text-ink-muted">
        Prices abroad. Set in each currency, not converted from RM. A plan with no price there is not offered in that region.
      </p>
      {abroad.map((region) => (
        <PriceRow key={region.currency} plan={plan} region={region} onSaved={onSaved} />
      ))}
    </div>
  );
}
