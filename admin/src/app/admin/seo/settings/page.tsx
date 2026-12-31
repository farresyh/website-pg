"use client";

/** ADR-029 decision 2/10: SEO-2 defaults + SEO-7 pixel IDs + JSON-LD toggles. */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Label } from "@/components/ui/label";
import SharedTextNote from "@/components/seo/SharedTextNote";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ImageUrlInput } from "@/components/gallery/ImageUrlInput";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { getSeoSettings, updateSeoSettings, type SeoSettings } from "@/lib/seo";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";

/** Same inline pattern as PlatformSettingsSection.tsx — no shared Switch component exists yet. */

export default function SeoGlobalSettingsPage() {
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
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load SEO settings."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleSave() {
    if (!session || !settings) return;
    setSaving(true);
    try {
      const updated = await updateSeoSettings({
        default_meta_title: settings.default_meta_title || null,
        default_meta_description: settings.default_meta_description || null,
        default_og_image: settings.default_og_image || null,
        ga_measurement_id: settings.ga_measurement_id || null,
        fb_pixel_id: settings.fb_pixel_id || null,
        tiktok_pixel_id: settings.tiktok_pixel_id || null,
        schema_organization_enabled: settings.schema_organization_enabled,
        schema_product_enabled: settings.schema_product_enabled,
        schema_breadcrumb_enabled: settings.schema_breadcrumb_enabled,
      });
      setSettings(updated);
      notify.success("SEO settings saved");
    } catch (err) {
      notify.error("Could not save SEO settings", err instanceof ApiError ? err.message : "Action failed.");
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
        <h1 className="text-xl font-semibold text-ink">Global SEO Settings</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Storefront-wide defaults, tracking pixel IDs, and JSON-LD structured data toggles.
        </p>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>
      )}

      <div className="space-y-6">
        <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
          <h2 className="mb-4 text-sm font-semibold text-ink">Home Page Meta (SEO-2)</h2>
          <p className="mb-4 text-theme-xs text-ink-muted">
            Title and description of Malaysia&apos;s home page. Game pages use the Meta Templates, never this text.
          </p>
          <SharedTextNote className="mb-4" />
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Label htmlFor="default_meta_title">Home page meta title ({(settings.default_meta_title ?? "").length}/70)</Label>
              <Input
                id="default_meta_title"
                maxLength={70}
                value={settings.default_meta_title ?? ""}
                onChange={(e) => setSettings({ ...settings, default_meta_title: e.target.value })}
              />
            </div>
            <div className="sm:col-span-2">
              <Label htmlFor="default_meta_description">Home page meta description ({(settings.default_meta_description ?? "").length}/160)</Label>
              <Textarea
                id="default_meta_description"
                maxLength={160}
                rows={3}
                value={settings.default_meta_description ?? ""}
                onChange={(e) => setSettings({ ...settings, default_meta_description: e.target.value })}
              />
            </div>
            <div className="sm:col-span-2">
              <Label htmlFor="default_og_image">Default OG image URL</Label>
              <ImageUrlInput
                id="default_og_image"
                value={settings.default_og_image ?? ""}
                onChange={(url) => setSettings({ ...settings, default_og_image: url })}
              />
            </div>
          </div>
        </div>

        <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
          <h2 className="mb-4 text-sm font-semibold text-ink">Tracking Pixels (SEO-7)</h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
              <Label htmlFor="ga">Google Analytics Measurement ID</Label>
              <Input id="ga" placeholder="G-XXXXXXX" value={settings.ga_measurement_id ?? ""} onChange={(e) => setSettings({ ...settings, ga_measurement_id: e.target.value })} />
            </div>
            <div>
              <Label htmlFor="fb">Facebook Pixel ID</Label>
              <Input id="fb" value={settings.fb_pixel_id ?? ""} onChange={(e) => setSettings({ ...settings, fb_pixel_id: e.target.value })} />
            </div>
            <div>
              <Label htmlFor="tiktok">TikTok Pixel ID</Label>
              <Input id="tiktok" value={settings.tiktok_pixel_id ?? ""} onChange={(e) => setSettings({ ...settings, tiktok_pixel_id: e.target.value })} />
            </div>
          </div>
        </div>

        <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
          <h2 className="mb-4 text-sm font-semibold text-ink">Structured Data (JSON-LD)</h2>
          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-sm text-ink">Organization schema</span>
              <Switch
                checked={settings.schema_organization_enabled}
                onChange={(checked) => setSettings({ ...settings, schema_organization_enabled: checked })}
              />
            </div>
            <div className="flex items-center justify-between">
              <span className="text-sm text-ink">Product schema (per game)</span>
              <Switch
                checked={settings.schema_product_enabled}
                onChange={(checked) => setSettings({ ...settings, schema_product_enabled: checked })}
              />
            </div>
            <div className="flex items-center justify-between">
              <span className="text-sm text-ink">Breadcrumb schema</span>
              <Switch
                checked={settings.schema_breadcrumb_enabled}
                onChange={(checked) => setSettings({ ...settings, schema_breadcrumb_enabled: checked })}
              />
            </div>
          </div>
        </div>
      </div>

      <div className="mt-6 flex justify-end gap-3 border-t border-border pt-5">
        <Button type="button" onClick={handleSave} disabled={saving}>
          {saving ? "Saving…" : "Save Settings"}
        </Button>
      </div>
    </div>
  );
}
