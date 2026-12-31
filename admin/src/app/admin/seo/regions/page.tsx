"use client";

/**
 * ADR-154 2026-12-16 PR 7b-3 addendum: each foreign region's SEO text, one
 * set per region for every brand that sells there. Malaysia's text stays on
 * Global Settings and Meta Templates. A blank field uses the storefront's
 * English default, never Malaysia's text. Listed even before a brand sells
 * in the region, so the text is ready when it opens.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Label } from "@/components/ui/label";
import SharedTextNote from "@/components/seo/SharedTextNote";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { Tabs, TabsIndicator, TabsList, TabsPanel, TabsPanels, TabsTab } from "@/components/ui/tabs";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { listSeoRegionTexts, updateSeoRegionText, type SeoRegionText } from "@/lib/seo";

const FIELDS: { key: keyof Omit<SeoRegionText, "region" | "country">; label: string; placeholder: string; long?: boolean }[] = [
  { key: "default_meta_title", label: "Home page meta title", placeholder: "{store_name} - Game Top Up in {country}" },
  {
    key: "default_meta_description",
    label: "Home page meta description",
    placeholder: "Top up diamonds, UC and game credits at {store_name}. Pick a game, enter your ID and pay. No account needed.",
    long: true,
  },
  { key: "meta_title_template", label: "Game meta title template", placeholder: "{game_name} Top Up, Pay in {currency} | {store_name}" },
  {
    key: "meta_description_template",
    label: "Game meta description template",
    placeholder: "Top up {game_name} at {store_name}. Enter your ID, pick a package and pay in {currency}. No account needed.",
    long: true,
  },
];

export default function SeoRegionsPage() {
  const router = useRouter();
  const session = useClientSession();
  const [regions, setRegions] = useState<SeoRegionText[] | null>(null);
  const [tab, setTab] = useState<SeoRegionText["region"]>("SG");
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    listSeoRegionTexts()
      .then(setRegions)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load region SEO text."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const edit = (region: SeoRegionText["region"], key: (typeof FIELDS)[number]["key"], value: string) =>
    setRegions((all) => all && all.map((r) => (r.region === region ? { ...r, [key]: value } : r)));

  async function save(text: SeoRegionText) {
    setSaving(true);
    try {
      const saved = await updateSeoRegionText(text.region, {
        default_meta_title: text.default_meta_title || null,
        default_meta_description: text.default_meta_description || null,
        meta_title_template: text.meta_title_template || null,
        meta_description_template: text.meta_description_template || null,
      });
      setRegions((all) => all && all.map((r) => (r.region === saved.region ? saved : r)));
      notify.success(`${saved.country.replace(/^the /, "")} SEO text saved`);
    } catch (err) {
      notify.error("Could not save region SEO text", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  if (!session || !regions) {
    return <p className="text-sm text-ink-muted">{error ?? "Loading…"}</p>;
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Region SEO Text</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Titles and descriptions for <code>/sg</code> and <code>/ph</code>, in English. Malaysia&apos;s are on Global Settings and Meta
          Templates. A blank field uses the storefront&apos;s English default, never Malaysia&apos;s text. Tokens: <code>{"{store_name}"}</code>,{" "}
          <code>{"{game_name}"}</code> (templates), <code>{"{country}"}</code>, <code>{"{currency}"}</code>.
        </p>
        <SharedTextNote className="mt-3" />
      </div>

      <Tabs value={tab} onValueChange={(e) => setTab(e.value as SeoRegionText["region"])}>
        <TabsList>
          {regions.map((r) => (
            <TabsTab key={r.region} value={r.region}>
              {r.country.replace(/^the /, "")}
            </TabsTab>
          ))}
          <TabsIndicator />
        </TabsList>
        <TabsPanels>
          {regions.map((r) => (
            <TabsPanel key={r.region} value={r.region}>
              <div className="rounded-lg border border-border bg-surface p-5 shadow-xs">
                <div className="space-y-4">
                  {FIELDS.map((f) => {
                    const id = `${r.region}-${f.key}`;
                    const value = r[f.key] ?? "";
                    return (
                      <div key={f.key}>
                        <Label htmlFor={id}>{f.label}</Label>
                        {f.long ? (
                          <Textarea id={id} rows={3} placeholder={f.placeholder} value={value} onChange={(e) => edit(r.region, f.key, e.target.value)} />
                        ) : (
                          <Input id={id} placeholder={f.placeholder} value={value} onChange={(e) => edit(r.region, f.key, e.target.value)} />
                        )}
                      </div>
                    );
                  })}
                </div>
              </div>
              <div className="mt-6 flex justify-end gap-3 border-t border-border pt-5">
                <Button type="button" onClick={() => save(r)} disabled={saving}>
                  {saving ? "Saving…" : "Save"}
                </Button>
              </div>
            </TabsPanel>
          ))}
        </TabsPanels>
      </Tabs>
    </div>
  );
}
