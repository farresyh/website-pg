"use client";

/**
 * ADR-154 2026-12-15 PR 5 addendum, points 9–10: one plan's fee and quota in
 * each foreign currency, set by the founder (never converted from MYR). A
 * plan with no price in a currency is not offered in that region.
 */

import { useState } from "react";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Button } from "@/components/ui/button";
import { updateMembershipPlanPrice, type AbroadCurrency, type MembershipPlan } from "@/lib/membership";

const CURRENCIES: { currency: AbroadCurrency; region: string }[] = [
  { currency: "SGD", region: "Singapore" },
  { currency: "PHP", region: "Philippines" },
];

const toMajor = (minor: number | undefined) => (minor === undefined ? "" : String(minor / 100));

function PriceRow({ plan, currency, region, onSaved }: { plan: MembershipPlan; currency: AbroadCurrency; region: string; onSaved: () => void }) {
  const current = plan.prices?.find((p) => p.currency === currency);
  const [fee, setFee] = useState(toMajor(current?.fee_minor));
  const [quota, setQuota] = useState(toMajor(current?.quota_minor));
  const [saving, setSaving] = useState(false);
  const id = `${currency}-${plan.id}`;

  async function save() {
    const feeMinor = Math.round(parseFloat(fee) * 100);
    const quotaMinor = Math.round(parseFloat(quota) * 100);
    if (!Number.isFinite(feeMinor) || feeMinor < 1 || !Number.isFinite(quotaMinor) || quotaMinor < 0) {
      notify.stickyError(`Could not save the ${currency} price`, "Enter a fee above zero and a quota of zero or more.");
      return;
    }
    setSaving(true);
    try {
      await updateMembershipPlanPrice(plan.id, currency, { fee_minor: feeMinor, quota_minor: quotaMinor });
      notify.success(`${region} price saved`);
      onSaved();
    } catch (err) {
      notify.stickyError(`Could not save the ${currency} price`, err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
      <div>
        <Label htmlFor={`fee-${id}`}>{region}: monthly fee ({currency})</Label>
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
  );
}

export default function PlanPricesAbroad({ plan, onSaved }: { plan: MembershipPlan; onSaved: () => void }) {
  return (
    <div className="mt-4 space-y-3 border-t border-border pt-4">
      <p className="text-theme-xs font-medium text-ink-muted">
        Prices abroad. Set in each currency, not converted from RM. A plan with no price there is not offered in that region.
      </p>
      {CURRENCIES.map(({ currency, region }) => (
        <PriceRow key={currency} plan={plan} currency={currency} region={region} onSaved={onSaved} />
      ))}
    </div>
  );
}
