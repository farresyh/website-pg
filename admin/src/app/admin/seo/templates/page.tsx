"use client";

/**
 * ADR-029 decision 2 (SEO-3) / addendum decision 8: template placeholder
 * syntax reuses ADR-028 addendum decision 13's exact {store_name}/
 * {game_name} convention — substituted at storefront render time only,
 * an unrecognized token left verbatim, no error.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Label } from "@/components/ui/label";
import SharedTextNote from "@/components/seo/SharedTextNote";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { getSeoSettings, updateSeoSettings, type SeoSettings } from "@/lib/seo";
import { Textarea } from "@/components/ui/textarea";

export default function SeoTemplatesPage() {
  const router = useRouter();
  const session = useClientSession();
  const [settings, setSettings] = useState<SeoSettings | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    getSeoSettings()
      .then(setSettings)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load templates."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleSave() {
    if (!session || !settings) return;
    setSaving(true);
    try {
      const updated = await updateSeoSettings({
        meta_title_template: settings.meta_title_template || null,
        meta_description_template: settings.meta_description_template || null,
      });
      setSettings(updated);
      notify.success("Templates saved");
    } catch (err) {
      notify.error("Could not save templates", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  if (!session || !settings) {
    return <p className="text-sm text-ink-muted">{error ?? "Loading…"}</p>;
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Meta Templates</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Pattern used for every game page&apos;s meta title/description. Supported tokens: <code>{"{game_name}"}</code>, <code>{"{store_name}"}</code>, <code>{"{country}"}</code>, <code>{"{currency}"}</code> — any other brace sequence is left as-is.
        </p>
        <SharedTextNote className="mt-3" />
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>
      )}

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="space-y-4">
          <div>
            <Label htmlFor="title_template">Meta title template</Label>
            <Input
              id="title_template"
              placeholder="{game_name} Top Up — {store_name}"
              value={settings.meta_title_template ?? ""}
              onChange={(e) => setSettings({ ...settings, meta_title_template: e.target.value })}
            />
          </div>
          <div>
            <Label htmlFor="description_template">Meta description template</Label>
            <Textarea
              id="description_template"
              rows={3}
              placeholder="Top up {game_name} instantly at {store_name}. Fast, secure, guest checkout."
              value={settings.meta_description_template ?? ""}
              onChange={(e) => setSettings({ ...settings, meta_description_template: e.target.value })}
            />
          </div>
        </div>
      </div>

      <div className="mt-6 flex justify-end gap-3 border-t border-border pt-5">
        <Button type="button" onClick={handleSave} disabled={saving}>
          {saving ? "Saving…" : "Save Templates"}
        </Button>
      </div>
    </div>
  );
}
