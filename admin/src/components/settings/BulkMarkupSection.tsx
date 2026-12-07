"use client";

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { applyBulkMarkup } from "@/lib/settings";

export default function BulkMarkupSection() {
  const [markupPercent, setMarkupPercent] = useState("");
  const [applyingMarkup, setApplyingMarkup] = useState(false);
  const [markupResult, setMarkupResult] = useState<string | null>(null);

  async function handleApplyMarkup() {
    const percent = parseFloat(markupPercent);
    if (!Number.isFinite(percent) || percent < 0) {
      notify.error("Enter a valid markup percentage.");
      return;
    }
    if (!confirm(`Apply ${percent}% markup to every package, active or inactive? This recomputes standard_selling_price for all of them (combos with a Custom Markup % or Custom Price override are left untouched) and cannot be undone in bulk.`)) {
      return;
    }

    setApplyingMarkup(true);
    setMarkupResult(null);
    try {
      const result = await applyBulkMarkup(percent);
      setMarkupResult(`${result.packages_updated} package${result.packages_updated === 1 ? "" : "s"} updated.`);
      notify.success("Bulk markup applied", `${result.packages_updated} package${result.packages_updated === 1 ? "" : "s"} updated.`);
    } catch (err) {
      notify.error("Could not apply bulk markup", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setApplyingMarkup(false);
    }
  }

  return (
      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <h3 className="mb-1 text-sm font-semibold text-ink">Bulk markup update</h3>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Applies a markup % to every package&apos;s (active or inactive) <code>markup_percent</code>, recomputing{" "}
          <code>standard_selling_price</code> for each. Combo packages follow along via their Sum of Components price —
          a combo with a Custom Markup % or Custom Price override keeps that override untouched.
        </p>
        <div className="flex items-end gap-3">
          <div className="w-32">
            <Label htmlFor="markup_percent">Markup %</Label>
            <Input id="markup_percent" value={markupPercent} onChange={(e) => setMarkupPercent(e.target.value)} placeholder="15" />
          </div>
          <Button type="button" variant="outlined" size="small" onClick={handleApplyMarkup} disabled={applyingMarkup || !markupPercent}>
            {applyingMarkup ? "Applying…" : "Apply to All Packages"}
          </Button>
        </div>
        {markupResult && <p className="mt-2 text-theme-xs text-success-ink">{markupResult}</p>}
      </div>
  );
}
