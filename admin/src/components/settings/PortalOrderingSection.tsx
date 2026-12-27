"use client";

/** ADR-159 decision 17: opens or closes ordering in the reseller portal for everyone. Saving needs MFA step-up. */

import { useState } from "react";
import { Switch } from "@/components/ui/switch";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { updatePortalOrdering, type PlatformSettings } from "@/lib/settings";

export default function PortalOrderingSection({ platform, onSaved }: { platform: PlatformSettings; onSaved: () => void }) {
  const [saving, setSaving] = useState(false);

  async function change(open: boolean) {
    setSaving(true);
    try {
      await updatePortalOrdering(open);
      notify.success(open ? "Portal ordering is open for all resellers" : "Portal ordering is closed");
      onSaved();
    } catch (err) {
      notify.error("Could not change portal ordering", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex items-start justify-between gap-4 rounded-lg border border-border bg-surface p-5 shadow-xs">
      <div>
        <h3 className="mb-1 text-sm font-semibold text-ink">Ordering in the reseller portal</h3>
        <p className="text-theme-xs text-ink-muted">
          On: every reseller can order in the portal from its Purchase Balance. Off: only resellers with early ordering
          turned on in Resellers → Portal Users. The API and the WhatsApp bot are not affected.
        </p>
      </div>
      <Switch checked={platform.portal_ordering_open} onChange={change} disabled={saving} ariaLabel="Ordering in the reseller portal" />
    </div>
  );
}
