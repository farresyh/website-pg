"use client";

/**
 * ADR-140 decisions 6, 8 and 12 and the 2026-12-17 addendum: a game's own page
 * content, one tab per locale (`GameContentEditor`), above the per-game SEO
 * exceptions, on the PrimeReact kit. The backend decides who sees the content;
 * this screen just writes it.
 */

import { useEffect, useState } from "react";
import { useParams, useRouter } from "next/navigation";
import Link from "next/link";
import { Label } from "@/components/ui/label";
import SharedTextNote from "@/components/seo/SharedTextNote";
import GameContentEditor, { CONTENT_STATUS_TAG } from "@/components/seo/GameContentEditor";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { Switch } from "@/components/ui/switch";
import { Tabs, TabsIndicator, TabsList, TabsPanel, TabsPanels, TabsTab } from "@/components/ui/tabs";
import { ImageUrlInput } from "@/components/gallery/ImageUrlInput";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { getGameSeo, localeName, updateGameSeo, type GameSeoDetail } from "@/lib/seo";

const CARD = "rounded-lg border border-border bg-surface p-5";

export default function GameSeoEditPage() {
  const router = useRouter();
  const params = useParams<{ id: string }>();
  const gameId = Number(params.id);

  const session = useClientSession();
  const [game, setGame] = useState<GameSeoDetail | null>(null);
  const [tab, setTab] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [savingSeo, setSavingSeo] = useState(false);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    getGameSeo(gameId)
      .then((loaded) => {
        setGame(loaded);
        setTab(loaded.contents[0]?.locale ?? null);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load game."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [gameId]);

  async function handleSaveSeo() {
    if (!session || !game) return;
    setSavingSeo(true);
    try {
      const updated = await updateGameSeo(gameId, {
        seo_title: game.seo_title || null,
        seo_description: game.seo_description || null,
        seo_og_image: game.seo_og_image || null,
        schema_brand: game.schema_brand || null,
        schema_category: game.schema_category || null,
        no_index: game.no_index,
      });
      setGame(updated);
      notify.success("Game SEO saved");
    } catch (err) {
      notify.error("Could not save game SEO", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSavingSeo(false);
    }
  }

  if (!session || !game || !tab) {
    return <p className="text-sm text-ink-muted">{error ?? "Loading…"}</p>;
  }

  return (
    <div>
      <div className="mb-6">
        <Link href="/admin/seo/games" className="text-sm text-cyan-ink hover:underline">← Back to Game SEO</Link>
        <div className="mt-2 flex flex-wrap items-center gap-3">
          <h1 className="text-xl font-semibold text-ink">{game.name}</h1>
          {game.contents.map((entry) => (
            <Tag key={entry.locale} severity={CONTENT_STATUS_TAG[entry.status].severity}>
              {localeName(entry.locale)}: {CONTENT_STATUS_TAG[entry.status].label}
            </Tag>
          ))}
        </div>
      </div>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}

      <div className="space-y-6">
        {/* ADR-140 2026-12-17 addendum: one tab per content locale, each saved and published on its own. */}
        <Tabs value={tab} onValueChange={(e) => setTab(String(e.value))}>
          <TabsList>
            {game.contents.map((entry) => (
              <TabsTab key={entry.locale} value={entry.locale}>
                {localeName(entry.locale)} ({entry.regions.join(", ")})
              </TabsTab>
            ))}
            <TabsIndicator />
          </TabsList>
          <TabsPanels>
            {game.contents.map((entry) => (
              <TabsPanel key={entry.locale} value={entry.locale}>
                <GameContentEditor
                  gameId={gameId}
                  entry={entry}
                  onSaved={(updated) => setGame({ ...game, contents: updated.contents })}
                />
              </TabsPanel>
            ))}
          </TabsPanels>
        </Tabs>

        <div className={CARD}>
          <h2 className="text-sm font-semibold text-ink">Meta overrides</h2>
          {/* ADR-120 decision 5: per-game SEO is shared by every brand, so it's for exceptions. */}
          <p className="mb-4 mt-1 text-sm text-ink-muted">
            Leave blank to use the summary, then the Meta Templates. Shown on every brand&apos;s storefront — use <code>{"{store_name}"}</code> (and <code>{"{game_name}"}</code>) rather than a store name.
          </p>
          <SharedTextNote className="mb-4" />
          <div className="space-y-4">
            <div>
              <Label htmlFor="seo_title">SEO title ({(game.seo_title ?? "").length}/70)</Label>
              <Input id="seo_title" maxLength={70} value={game.seo_title ?? ""} onChange={(e) => setGame({ ...game, seo_title: e.target.value })} />
            </div>
            <div>
              <Label htmlFor="seo_description">SEO description ({(game.seo_description ?? "").length}/160)</Label>
              <Textarea
                id="seo_description"
                maxLength={160}
                rows={3}
                value={game.seo_description ?? ""}
                onChange={(e) => setGame({ ...game, seo_description: e.target.value })}
              />
            </div>
          </div>
        </div>

        <div className={CARD}>
          <h2 className="mb-4 text-sm font-semibold text-ink">Open Graph Image</h2>
          <div className="flex items-end gap-3">
            <div className="flex-1">
              <Label htmlFor="seo_og_image">OG image URL</Label>
              <ImageUrlInput id="seo_og_image" value={game.seo_og_image ?? ""} onChange={(url) => setGame({ ...game, seo_og_image: url })} />
            </div>
            <Button
              type="button"
              variant="outlined"
              disabled={!game.image_url}
              onClick={() => game.image_url && setGame({ ...game, seo_og_image: game.image_url })}
            >
              Use Game Image
            </Button>
          </div>
        </div>

        <div className={CARD}>
          <h2 className="mb-4 text-sm font-semibold text-ink">Structured Data</h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <Label htmlFor="schema_brand">Brand</Label>
              <Input id="schema_brand" value={game.schema_brand ?? ""} onChange={(e) => setGame({ ...game, schema_brand: e.target.value })} />
            </div>
            <div>
              <Label htmlFor="schema_category">Category</Label>
              <Input id="schema_category" value={game.schema_category ?? ""} onChange={(e) => setGame({ ...game, schema_category: e.target.value })} />
            </div>
          </div>
          <div className="mt-4 flex items-center justify-between">
            <div>
              <span className="text-sm text-ink">Noindex this page</span>
              <p className="text-xs text-ink-muted">Tells search engines not to index this game&apos;s page. A noindex game is also left out of the sitemap and llms.txt.</p>
            </div>
            <Switch checked={game.no_index} onChange={(v) => setGame({ ...game, no_index: v })} ariaLabel="Noindex this page" />
          </div>
          <div className="mt-5 flex justify-end">
            <Button type="button" onClick={handleSaveSeo} disabled={savingSeo}>
              {savingSeo ? "Saving…" : "Save SEO overrides"}
            </Button>
          </div>
        </div>
      </div>
    </div>
  );
}
