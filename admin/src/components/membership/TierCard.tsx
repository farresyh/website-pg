"use client";

/**
 * ADR-027 decisions 14/15/19 — one of the two fixed membership_plans
 * rows, editable in place (name / fee / quota / discount %) with a live
 * "Preview Pricing Impact" against a real package. Split out of
 * /admin/membership's page.tsx (ADR-068 PR-3).
 */

import { useState } from "react";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Button } from "@/components/ui/button";
import PlanPricesAbroad from "@/components/membership/PlanPricesAbroad";
import {
  previewMembershipPricing,
  updateMembershipPlan,
  type MembershipPlan,
  type MembershipPricingPreview,
} from "@/lib/membership";
import { formatRm } from "@/lib/money";

function PreviewCard({ preview }: { preview: MembershipPricingPreview }) {
  if (preview.package_name === null) {
    return <p className="text-theme-xs text-ink-muted">No active packages yet — nothing to preview against.</p>;
  }

  return (
    <div className="rounded-lg border border-border bg-subtle p-3">
      <p className="text-theme-xs font-medium text-ink">{preview.package_name} (example package)</p>

      <div className="mt-2 flex items-center gap-1.5 text-theme-xs text-ink-muted">
        <span>Package markup {preview.package_markup_percent}%</span>
        <span>→</span>
        <span>your discount {preview.discount_percent}%</span>
        <span>→</span>
        <span className="font-semibold text-ink">effective markup {preview.effective_markup_percent}%</span>
      </div>

      <div className="mt-3 flex items-center justify-between">
        <p className="text-theme-xs text-ink-muted">
          You give up {formatRm(preview.margin_forgone_sen)} margin per sale at this tier.
        </p>
        <div className="flex items-center gap-2">
          <span className="rounded-full bg-success-surface px-2 py-0.5 text-theme-xs font-bold text-success-ink">
            Save {preview.savings_percent}%
          </span>
          <div className="text-right">
            <p className="text-sm font-bold text-success-ink">{formatRm(preview.member_price_sen)}</p>
            <p className="text-theme-xs text-ink-subtle line-through">{formatRm(preview.normal_price_sen)}</p>
          </div>
        </div>
      </div>
    </div>
  );
}

export default function TierCard({ plan, onSaved }: { plan: MembershipPlan; onSaved: () => void }) {
  const [name, setName] = useState(plan.name);
  const [feeRm, setFeeRm] = useState(String(plan.fee_sen / 100));
  const [quotaRm, setQuotaRm] = useState(String(plan.quota_sen / 100));
  const [discountPercent, setDiscountPercent] = useState(plan.discount_percent);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const [preview, setPreview] = useState<MembershipPricingPreview | null>(null);
  const [previewing, setPreviewing] = useState(false);
  const [previewError, setPreviewError] = useState<string | null>(null);

  // 2026-09-20 addendum: a soft warning, not a hard block — the founder's
  // own final tier numbers deliberately set quota_sen above break-even
  // (maximizing member value over a per-member safety guarantee), so
  // this only surfaces the resulting exposure for the admin to weigh,
  // never rejects a save. Derived from the last "Preview Pricing Impact"
  // click's real package markup/effective-markup (the only place those
  // numbers exist) plus the currently-typed fee/quota — so it goes stale
  // exactly like the preview card above it already does if discount_percent
  // changes without re-previewing.
  const quotaExposure = (() => {
    if (preview === null || preview.package_name === null) return null;
    const { package_markup_percent: markup, effective_markup_percent: eff } = preview;
    if (markup <= eff) return null;
    const fee = parseFloat(feeRm);
    const quota = parseFloat(quotaRm);
    if (!Number.isFinite(fee) || !Number.isFinite(quota)) return null;

    const forgoneRatePerRm = (markup - eff) / (100 + eff);
    const breakEvenRm = fee / forgoneRatePerRm;
    const maxMonthlyLossRm = quota * forgoneRatePerRm - fee;

    return maxMonthlyLossRm > 0 ? { breakEvenRm, maxMonthlyLossRm } : null;
  })();

  async function handlePreview() {
    const discount = parseFloat(discountPercent);
    if (!Number.isFinite(discount) || discount < 0) {
      setPreviewError("Enter a valid discount percentage first.");
      return;
    }

    setPreviewing(true);
    setPreviewError(null);
    try {
      setPreview(await previewMembershipPricing(discount));
    } catch (err) {
      setPreviewError(err instanceof ApiError ? err.message : "Could not preview this discount.");
    } finally {
      setPreviewing(false);
    }
  }

  async function handleSave() {
    const feeSen = Math.round(parseFloat(feeRm) * 100);
    const quotaSen = Math.round(parseFloat(quotaRm) * 100);
    const discount = parseFloat(discountPercent);

    if (!Number.isFinite(feeSen) || feeSen < 0) {
      setError("Enter a valid monthly fee.");
      return;
    }
    if (!Number.isFinite(quotaSen) || quotaSen < 0) {
      setError("Enter a valid monthly quota.");
      return;
    }
    if (!Number.isFinite(discount) || discount < 0) {
      setError("Enter a valid discount percentage.");
      return;
    }

    setSaving(true);
    try {
      await updateMembershipPlan(plan.id, {
        name,
        fee_sen: feeSen,
        quota_sen: quotaSen,
        discount_percent: discountPercent,
      });
      notify.success("Tier saved");
      onSaved();
    } catch (err) {
      notify.stickyError("Could not save this tier", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
      <Input value={name} onChange={(e) => setName(e.target.value)} className="mb-4 font-semibold" />

      {error && (
        <p className="mb-3 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div>
          <Label htmlFor={`fee-${plan.id}`}>Monthly fee (RM)</Label>
          <Input id={`fee-${plan.id}`} value={feeRm} onChange={(e) => setFeeRm(e.target.value)} placeholder="8.90" />
        </div>
        <div>
          <Label htmlFor={`quota-${plan.id}`}>Monthly quota (RM)</Label>
          <Input id={`quota-${plan.id}`} value={quotaRm} onChange={(e) => setQuotaRm(e.target.value)} placeholder="100" />
        </div>
        <div>
          <Label htmlFor={`discount-${plan.id}`}>Discount off package markup (%)</Label>
          <Input id={`discount-${plan.id}`} value={discountPercent} onChange={(e) => setDiscountPercent(e.target.value)} placeholder="50" />
        </div>
      </div>

      <p className="mt-3 text-theme-xs text-ink-muted">
        Reduces each package&apos;s own markup % by this amount for members on this tier — never below cost price. Doesn&apos;t apply to
        a flat member-wide price.
      </p>

      <div className="mt-4 flex items-center justify-between gap-3">
        <Button type="button" variant="outlined" size="small" onClick={handlePreview} disabled={previewing}>
          {previewing ? "Previewing…" : "Preview Pricing Impact"}
        </Button>
        <div className="flex items-center gap-3">
          <Button type="button" onClick={handleSave} disabled={saving}>
            {saving ? "Saving…" : "Save Tier"}
          </Button>
        </div>
      </div>

      {previewError && (
        <p className="mt-3 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {previewError}
        </p>
      )}

      {preview !== null && (
        <div className="mt-4 border-t border-border pt-4">
          <p className="mb-2 text-theme-xs font-medium text-ink-muted">
            How this discount breaks down against a real package right now — and what it costs you per sale:
          </p>
          <PreviewCard preview={preview} />
        </div>
      )}

      <PlanPricesAbroad plan={plan} onSaved={onSaved} />

      {quotaExposure && (
        <p className="mt-3 rounded-lg bg-warning-surface px-3 py-2 text-theme-xs text-warning-ink">
          This tier&apos;s quota ({formatRm(Math.round(parseFloat(quotaRm) * 100))}) sits above its break-even ({formatRm(Math.round(quotaExposure.breakEvenRm * 100))}) — a member who
          uses the full quota costs up to <strong>{formatRm(Math.round(quotaExposure.maxMonthlyLossRm * 100))}/month</strong> more than a
          standard-price customer. Not blocked — just worth knowing before saving.
        </p>
      )}
    </div>
  );
}
