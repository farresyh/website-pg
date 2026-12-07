"use client";

/**
 * ADR-124 decision 10 (+ its 2026-10-18 addendum): when a customer's game
 * login is wiped, how often a super admin may reveal one, and the consent
 * the customer ticks at checkout. Saving needs MFA step-up.
 */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { updateCustomerLoginPolicy, type PlatformSettings } from "@/lib/settings";
import { Textarea } from "@/components/ui/textarea";

const NUMBER_FIELDS = [
  {
    key: "credential_close_grace_hours",
    label: "Wipe after the order closes (hours)",
    help: "Delivered or compensated. The grace leaves time to check a \"not received\" complaint.",
  },
  {
    key: "credential_unpaid_hours",
    label: "Wipe an unpaid order after (hours)",
    help: "Counted from when the order was placed. Includes failed payments, since a late payment can still arrive.",
  },
  {
    key: "credential_max_days",
    label: "Wipe any login after (days)",
    help: "The ceiling, counted from when the login was last saved. Replacing it restarts the count.",
  },
  {
    key: "credential_reveal_limit_per_hour",
    label: "Reveals per admin per hour",
    help: "Each reveal is logged with the admin, field and IP.",
  },
] as const;

type NumberKey = (typeof NUMBER_FIELDS)[number]["key"];

export default function CustomerLoginPolicySection({
  platform,
  onSaved,
}: {
  platform: PlatformSettings;
  onSaved: () => void;
}) {
  const [numbers, setNumbers] = useState<Record<NumberKey, string>>(() =>
    Object.fromEntries(NUMBER_FIELDS.map((f) => [f.key, String(platform[f.key])])) as Record<NumberKey, string>,
  );
  const [consentText, setConsentText] = useState(platform.credential_consent_text ?? "");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function handleSave() {
    const parsed = Object.fromEntries(NUMBER_FIELDS.map((f) => [f.key, Number(numbers[f.key])])) as Record<NumberKey, number>;
    if (Object.values(parsed).some((n) => !Number.isInteger(n) || n < 1)) {
      setError("Every number must be a whole number of at least 1.");
      return;
    }

    setSaving(true);
    try {
      await updateCustomerLoginPolicy({ ...parsed, credential_consent_text: consentText });
      notify.success("Customer login policy saved");
      onSaved();
    } catch (err) {
      notify.error("Could not save the customer login policy", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="space-y-5">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <h3 className="mb-1 text-sm font-semibold text-ink">When a customer&apos;s login is wiped</h3>
        <p className="mb-4 text-theme-xs text-ink-muted">
          For games topped up through the customer&apos;s own login. Passwords are stored encrypted and wiped by a check
          that runs every 15 minutes. An open order that failed or needs review keeps its login, so it can be retried.
        </p>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          {NUMBER_FIELDS.map((f) => (
            <div key={f.key}>
              <Label htmlFor={f.key}>{f.label}</Label>
              <Input
                id={f.key}
                inputMode="numeric"
                value={numbers[f.key]}
                onChange={(e) => setNumbers((prev) => ({ ...prev, [f.key]: e.target.value }))}
              />
              <p className="mt-1 text-theme-xs text-ink-muted">{f.help}</p>
            </div>
          ))}
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <Label htmlFor="credential_consent_text">Consent the customer ticks before paying</Label>
        <Textarea
          id="credential_consent_text"
          value={consentText}
          onChange={(e) => setConsentText(e.target.value)}
          rows={3}
          maxLength={1000}
        />
        <p className="mt-1 text-theme-xs text-ink-muted">
          Each order keeps a copy of the text the customer agreed to, so editing it here doesn&apos;t change past orders.
        </p>
      </div>

      <div className="flex items-center justify-end gap-3">
        <Button type="button" onClick={handleSave} disabled={saving}>
          {saving ? "Saving…" : "Save Customer Login Policy"}
        </Button>
      </div>
    </div>
  );
}
