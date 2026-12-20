"use client";

/**
 * ADR-039 2026-12-20 addendum: where every ops alert goes (supplier balance,
 * backups, payments, security and the rest). Empty sends to every active
 * admin, so an alert never goes to nobody. Saving needs MFA step-up.
 */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { updateOpsAlertEmails, type PlatformSettings } from "@/lib/settings";

export default function AlertEmailsSection({ platform, onSaved }: { platform: PlatformSettings; onSaved: () => void }) {
  const [text, setText] = useState((platform.ops_alert_emails ?? []).join("\n"));
  const [saving, setSaving] = useState(false);

  async function handleSave() {
    const emails = text.split(/[\s,]+/).map((e) => e.trim()).filter(Boolean);
    setSaving(true);
    try {
      await updateOpsAlertEmails(emails);
      notify.success(emails.length ? "Alert emails saved" : "Alerts go to every active admin");
      onSaved();
    } catch (err) {
      notify.error("Could not save the alert emails", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
      <h3 className="mb-1 text-sm font-semibold text-ink">Alert emails</h3>
      <p className="mb-4 text-theme-xs text-ink-muted">
        Every system alert goes here: supplier balance, backups, payments, security and the rest. Customer, affiliate and
        reseller emails are not affected. Leave empty to send to every active admin.
      </p>
      <Label htmlFor="ops_alert_emails">One address per line</Label>
      <Textarea id="ops_alert_emails" value={text} onChange={(e) => setText(e.target.value)} rows={3} placeholder="business@pekangame.com" />
      <div className="mt-4 flex items-center justify-end">
        <Button type="button" onClick={handleSave} disabled={saving}>
          {saving ? "Saving…" : "Save Alert Emails"}
        </Button>
      </div>
    </div>
  );
}
