"use client";

import { useEffect, useState } from "react";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import {
  getStorefrontBranding,
  updateStorefrontBranding,
  type StorefrontBrandingResponse,
} from "@/lib/portal-storefront";
import { affiliateThemes, getTheme } from "@/lib/theme-presets";
import { Panel, ErrorNote } from "@/components/composites";
import { SaveButton, InactiveNotice, TabLoading } from "./shared";

// ADR-150: one list of complete themes, each light or dark. Digital Architect
// (owned brands only) is never offered here.
const SELECTABLE_THEMES = affiliateThemes();
const FALLBACK_THEME_ID = SELECTABLE_THEMES[0].id;

export default function ThemeTab() {
  const [data, setData] = useState<StorefrontBrandingResponse | null>(null);
  const [selectedTheme, setSelectedTheme] = useState<string>(FALLBACK_THEME_ID);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;
    let cancelled = false;
    getStorefrontBranding(session.token)
      .then((result) => {
        if (cancelled) return;
        setData(result);
        const current = result.branding.theme;
        setSelectedTheme(current && SELECTABLE_THEMES.some((theme) => theme.id === current) ? current : FALLBACK_THEME_ID);
      })
      .catch((err: unknown) => {
        if (!cancelled) setError(err instanceof ApiError ? err.message : "Could not load theme settings.");
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const writable = data?.writable ?? false;
  const currentTheme = data?.branding.theme ?? null;
  const active = getTheme(selectedTheme);
  const c = active.colors;

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!data) return;
    const session = getClientSession();
    if (!session) return;

    setError(null);
    setSaving(true);
    try {
      const result = await updateStorefrontBranding(session.token, {
        store_name: data.branding.store_name,
        theme: selectedTheme,
      });
      setData(result);
      setSaved(true);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not update theme.");
    } finally {
      setSaving(false);
    }
  }

  if (!data) return <TabLoading />;

  return (
    <div className="space-y-6">
      {!writable && <InactiveNotice />}
      {error && <ErrorNote message={error} />}

      <form onSubmit={handleSave} className="grid grid-cols-1 gap-8 lg:grid-cols-12">
        {/* Left Column: theme list */}
        <div className="lg:col-span-7 space-y-4">
          <Panel title="Theme">
            <div className="p-5">
              <p className="text-xs text-ink-subtle mb-4">
                Choose a theme for your storefront. Light and dark themes are fixed for every visitor. Click one to preview.
              </p>
              <div className="space-y-3">
              {SELECTABLE_THEMES.map((preset) => {
                const isSelected = selectedTheme === preset.id;
                const isSavedActive = currentTheme === preset.id;

                return (
                  <div
                    key={preset.id}
                    onClick={() => {
                      if (!writable) return;
                      setSelectedTheme(preset.id);
                      setSaved(false);
                    }}
                    className={`cursor-pointer rounded-xl border-2 p-4 transition-all ${
                      isSelected
                        ? "border-cyan-600 bg-cyan-50 shadow-sm"
                        : "border-border hover:border-border-control bg-surface"
                    }`}
                  >
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <div className="flex items-center gap-2">
                          <h4 className="font-semibold text-ink">
                            {preset.name}
                          </h4>
                          <span className="rounded-sm bg-subtle px-2 py-0.5 text-[10.5px] font-bold capitalize text-ink-muted">
                            {preset.mode}
                          </span>
                          {isSavedActive && (
                            <span className="rounded-sm bg-success-surface px-2 py-0.5 text-[10.5px] font-bold text-success-ink">
                              Active in Storefront
                            </span>
                          )}
                          {isSelected && !isSavedActive && (
                            <span className="rounded-full bg-cyan-50 px-2 py-0.5 text-[10.5px] font-bold text-cyan-ink">
                              Selected for Preview
                            </span>
                          )}
                        </div>
                        <p className="mt-0.5 text-xs font-medium text-ink-subtle">
                          {preset.tagline}
                        </p>
                        <p className="mt-1.5 text-xs text-ink-muted">
                          {preset.description}
                        </p>
                      </div>

                      {/* Swatch chips */}
                      <div className="flex items-center gap-1.5 shrink-0">
                        <span
                          title={`Primary: ${preset.colors.primary}`}
                          className="h-6 w-6 rounded-full border border-black/20 shadow-xs"
                          style={{ backgroundColor: preset.colors.primary }}
                        />
                        <span
                          title={`Secondary: ${preset.colors.secondary}`}
                          className="h-6 w-6 rounded-full border border-black/20 shadow-xs"
                          style={{ backgroundColor: preset.colors.secondary }}
                        />
                        <span
                          title={`Accent: ${preset.colors.tertiary}`}
                          className="h-6 w-6 rounded-full border border-black/20 shadow-xs"
                          style={{ backgroundColor: preset.colors.tertiary }}
                        />
                      </div>
                    </div>
                  </div>
                );
              })}
              </div>

              <div className="mt-6 border-t border-border pt-4">
                <SaveButton
                  saving={saving}
                  saved={saved}
                  disabled={!writable || selectedTheme === currentTheme}
                  label="Apply &amp; Save Theme"
                />
              </div>
            </div>
          </Panel>
        </div>

        {/* Right Column: Live Interactive Mockup Preview */}
        <div className="lg:col-span-5">
          <div className="sticky top-6">
            <Panel title="Live Storefront Preview">
              <div className="p-5">
                <p className="text-xs text-ink-subtle mb-3">
                  See how your theme colors look on actual storefront components.
                </p>
                {/* Mockup Frame — inline-styled from the chosen theme's colours, not the portal's own tokens, so it shows what customers see. */}
                <div
                  className="overflow-hidden rounded-xl border-2 p-4 shadow-[4px_4px_0_var(--pv-ink)]"
                  style={
                    {
                      backgroundColor: c.surface,
                      borderColor: c.ink,
                      "--pv-ink": c.ink,
                      "--pv-on": c["on-surface"],
                      "--pv-muted": c["on-surface-variant"],
                      "--pv-card": c["surface-container-lowest"],
                    } as React.CSSProperties
                  }
                >
                {/* Mockup Header */}
                <div className="flex items-center justify-between border-b-2 pb-3 mb-4" style={{ borderColor: c.ink }}>
                  <div className="flex items-center gap-2">
                    <div
                      className="h-7 w-7 rounded-md border-2 flex items-center justify-center font-bold text-xs shadow-[1.5px_1.5px_0_var(--pv-ink)]"
                      style={{
                        backgroundColor: c.primary,
                        color: c["on-primary"],
                        borderColor: c.ink,
                      }}
                    >
                      PG
                    </div>
                    <span className="font-bold text-sm tracking-tight" style={{ color: c["on-surface"] }}>
                      {data.branding.store_name || "Your Store"}
                    </span>
                  </div>
                  <span
                    className="rounded-md border-2 px-2.5 py-1 text-[11px] font-bold shadow-[1.5px_1.5px_0_var(--pv-ink)]"
                    style={{
                      backgroundColor: c.primary,
                      color: c["on-primary"],
                      borderColor: c.ink,
                    }}
                  >
                    Track Order
                  </span>
                </div>

                {/* Mockup Product Card */}
                <div className="rounded-lg border-2 p-3.5 shadow-[3px_3px_0_var(--pv-ink)]" style={{ backgroundColor: c["surface-container-lowest"], borderColor: c.ink }}>
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <span className="inline-block rounded border border-(--pv-ink)/20 bg-(--pv-ink)/5 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wider text-(--pv-muted)">
                        Popular Pick
                      </span>
                      <h5 className="mt-1 font-bold text-sm" style={{ color: c["on-surface"] }}>
                        Mobile Legends: Bang Bang
                      </h5>
                      <p className="text-xs text-(--pv-muted)">Moonton • Instant Delivery</p>
                    </div>
                    <span
                      className="rounded border-2 border-(--pv-ink) px-1.5 py-0.5 text-[10px] font-bold shadow-[1px_1px_0_var(--pv-ink)]"
                      style={{
                        backgroundColor: c["primary-fixed"],
                        color: c["on-primary-fixed"],
                      }}
                    >
                      Active
                    </span>
                  </div>

                  <div className="mt-3.5 flex items-center justify-between border-t-2 border-(--pv-ink)/10 pt-2.5">
                    <div>
                      <span className="text-[10px] uppercase font-bold text-(--pv-muted)">From</span>
                      <p
                        className="font-bold text-base"
                        style={{ color: c["primary-on-surface"] }}
                      >
                        RM 5.00
                      </p>
                    </div>
                    <button
                      type="button"
                      className="rounded-md border-2 border-(--pv-ink) px-3 py-1.5 text-xs font-bold shadow-[2px_2px_0_var(--pv-ink)] transition-transform active:translate-x-0.5 active:translate-y-0.5"
                      style={{
                        backgroundColor: c.primary,
                        color: c["on-primary"],
                      }}
                    >
                      Top Up Now
                    </button>
                  </div>
                </div>

                {/* Mockup Payment Strip */}
                <div className="mt-3 flex items-center justify-between rounded-md border-2 border-(--pv-ink)/15 bg-(--pv-card) p-2 text-[10.5px]">
                  <span className="font-semibold text-(--pv-muted)">Official Partners:</span>
                  <div className="flex items-center gap-1.5">
                    <span className="rounded bg-[#003B70] px-1.5 py-0.5 font-bold text-white text-[9.5px]">
                      FPX
                    </span>
                    <span className="rounded bg-[#ED0080] px-1.5 py-0.5 font-bold text-white text-[9.5px]">
                      DuitNow
                    </span>
                    <span
                      className="rounded px-1.5 py-0.5 font-bold text-[9.5px] border border-(--pv-ink)/20"
                      style={{
                        backgroundColor: c["primary-fixed"],
                        color: c["on-primary-fixed"],
                      }}
                    >
                      Secure payment
                    </span>
                  </div>
                </div>
              </div>

              <div className="mt-3 flex items-center justify-center gap-1.5 text-center text-xs text-ink-subtle">
                <span>Theme:</span>
                <strong className="text-ink">{active.name}</strong>
              </div>
            </div>
          </Panel>
          </div>
        </div>
      </form>
    </div>
  );
}
