"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { shortDate } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Badge, Button, Card, Eyebrow, Loading, Mono, Notice, PageTitle } from "@/components/clip/kit";
import { useClipSession } from "@/components/clip/useClipSession";
import { ClipApiError, connectPlatform, disconnectAccount, finishConnect, getAccounts, type ClipPlatform, type ConnectedAccount } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 F11, PR 7, G9 (FigCraft v2 "05 Connected accounts"). TikTok connects through Login Kit,
 * YouTube through Google OAuth (Y2); the platform's own screen sends the clipper back here with a
 * one-time `tiktok` or `youtube` code, which this tab finishes with its nonce (security review 2026-12-06), or an
 * `error` code. Removing warns first (2026-11-26 decision 5). Which platforms
 * may be connected comes from the API (Y10).
 */
const PLATFORMS: { id: ClipPlatform; name: string }[] = [
  { id: "tiktok", name: "TikTok" },
  { id: "youtube", name: "YouTube" },
];
const nameOf = (id: ClipPlatform) => PLATFORMS.find((p) => p.id === id)?.name ?? id;

export default function ClipAccountsPage() {
  const { locale, t } = useClip();
  const a = t.accounts;
  const session = useClipSession();
  const token = session?.token ?? null;
  const [accounts, setAccounts] = useState<ConnectedAccount[] | null>(null);
  const [open, setOpen] = useState<ClipPlatform[]>([]);
  const [max, setMax] = useState(3);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [opening, setOpening] = useState<ClipPlatform | null>(null);
  const [confirming, setConfirming] = useState<number | null>(null);

  const errors = a.errors as Record<string, string>;
  const load = useCallback(async () => {
    if (!token) return;
    try {
      const result = await getAccounts(token);
      setAccounts(result.accounts);
      setOpen(result.platforms ?? []);
      setMax(result.max_per_platform);
    } catch {
      setError(t.common.networkError);
    }
  }, [token, t]);

  const finishing = useRef(false);
  useEffect(() => {
    if (!token || finishing.current) return;
    finishing.current = true;
    (async () => {
      const params = new URLSearchParams(window.location.search);
      const code = params.get("error");
      const platform = PLATFORMS.map((p) => p.id).find((id) => params.get(id));
      const connect = platform && params.get(platform);
      if (code || connect) window.history.replaceState(null, "", "/accounts");
      if (code) setError(errors[code] ?? a.errors.connect_failed);
      if (!platform || !connect) return;
      try {
        await finishConnect(token, platform, connect);
        setNotice(fill(a.justConnected, { platform: nameOf(platform) }));
        await load();
      } catch (err) {
        setError(err instanceof ClipApiError && err.reason ? (errors[err.reason] ?? a.errors.connect_failed) : t.common.networkError);
      }
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- read the return codes once, once signed in
  }, [token]);

  useEffect(() => {
    (async () => {
      await load();
    })();
  }, [load]);

  async function connect(platform: ClipPlatform) {
    if (!token) return;
    setBusy(true);
    setOpening(platform);
    setError(null);
    try {
      window.location.assign((await connectPlatform(token, platform)).url);
    } catch (err) {
      setError(err instanceof ClipApiError && err.reason ? (errors[err.reason] ?? a.errors.connect_failed) : t.common.networkError);
      setBusy(false);
      setOpening(null);
    }
  }

  async function disconnect(id: number) {
    if (!token) return;
    setBusy(true);
    setError(null);
    try {
      await disconnectAccount(token, id);
      setConfirming(null);
      setNotice(a.disconnected);
      await load();
    } catch {
      setError(t.common.networkError);
    } finally {
      setBusy(false);
    }
  }

  if (accounts === null && !error) return <Loading label={t.common.loading} />;

  return (
    <div className="space-y-8">
      <PageTitle title={t.nav.accounts} lead={a.lead} />
      {error && <Notice tone="danger">{error}</Notice>}
      {notice && !error && <Notice tone="success">{notice}</Notice>}

      <div className="grid gap-6 lg:grid-cols-2">
        {PLATFORMS.map(({ id: platform, name }) => {
          const mine = (accounts ?? []).filter((acc) => acc.platform === platform);
          const isOpen = platform === "tiktok" || open.includes(platform);
          if (!isOpen && mine.length === 0) {
            return (
              <Card key={platform} className="p-5 md:p-6">
                <h2 className="font-pc-display text-xl font-semibold">{a.youtubeTitle}</h2>
                <p className="mt-4 rounded-[8px] border-2 border-dashed border-pc-outline bg-pc-low p-4 text-sm text-pc-muted">{a.youtubeSoon}</p>
              </Card>
            );
          }
          return (
            <Card key={platform} className="p-5 md:p-6">
              <div className="flex items-center justify-between gap-3">
                <h2 className="font-pc-display text-xl font-semibold">{platform === "youtube" ? a.youtubeTitle : name}</h2>
                <Mono className="text-sm text-pc-muted">{fill(a.countOf, { n: mine.length, max })}</Mono>
              </div>
              <ul className="mt-4 space-y-3">
                {mine.map((acc) => (
                  <li key={acc.id} className="rounded-[8px] border-2 border-pc-ink bg-pc-card p-3">
                    <div className="flex items-center gap-3">
                      <Avatar name={acc.display_name} url={acc.avatar_url} />
                      <div className="min-w-0 flex-1">
                        <p className="truncate font-semibold">{acc.display_name ?? name}</p>
                        <Mono className="text-xs text-pc-muted">{fill(a.connectedOn, { date: shortDate(acc.connected_at, locale) })}</Mono>
                      </div>
                      {acc.needs_reconnect ? <Badge kind="held">{a.reconnect}</Badge> : <Badge kind="counting">{a.verified}</Badge>}
                    </div>
                    {acc.needs_reconnect && <p className="mt-2 text-sm text-pc-muted">{fill(a.needsReconnect, { platform: name })}</p>}
                    {confirming === acc.id ? (
                      <div className="mt-3 space-y-3 rounded-[8px] border-2 border-pc-danger bg-pc-danger-container p-4">
                        <p className="font-semibold text-pc-danger">{fill(a.removeTitle, { name: acc.display_name ?? name })}</p>
                        <p className="text-sm">{fill(a.confirmText, { platform: name })}</p>
                        <div className="flex flex-wrap gap-2">
                          <Button variant="outline" onClick={() => setConfirming(null)} disabled={busy}>
                            {a.keep}
                          </Button>
                          <Button variant="danger" onClick={() => disconnect(acc.id)} disabled={busy}>
                            {a.remove}
                          </Button>
                        </div>
                      </div>
                    ) : (
                      <div className="mt-3 flex items-center gap-4">
                        {acc.needs_reconnect && (
                          <Button variant="primary" onClick={() => connect(platform)} disabled={busy}>
                            {a.reconnect}
                          </Button>
                        )}
                        <button type="button" onClick={() => setConfirming(acc.id)} disabled={busy} className="min-h-11 text-sm font-semibold text-pc-primary hover:underline disabled:text-pc-muted">
                          {a.remove}
                        </button>
                      </div>
                    )}
                  </li>
                ))}
                {mine.length === 0 && <li className="text-sm text-pc-muted">{a.none}</li>}
              </ul>
              {isOpen && mine.length < max && (
                <button
                  type="button"
                  onClick={() => connect(platform)}
                  disabled={busy}
                  className="mt-4 flex w-full items-center justify-center rounded-[8px] border-2 border-dashed border-pc-ink bg-pc-low px-4 py-4 text-sm font-semibold hover:bg-pc-container disabled:opacity-60"
                >
                  + {fill(opening === platform ? a.connecting : a.connect, { platform: name })}
                </button>
              )}
            </Card>
          );
        })}
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <Card className="p-5 md:p-6">
          <Eyebrow>{a.seeTitle}</Eyebrow>
          <p className="mt-2 text-sm">{a.see}</p>
          {(open.includes("youtube") || (accounts ?? []).some((acc) => acc.platform === "youtube")) && (
            <p className="mt-3 text-sm">
              {a.youtubeGoogle}{" "}
              <a href="https://myaccount.google.com/permissions" target="_blank" rel="noopener noreferrer" className="font-semibold text-pc-primary underline">
                myaccount.google.com/permissions
              </a>
            </p>
          )}
        </Card>
        <Card className="p-5 md:p-6">
          <Eyebrow>{a.neverTitle}</Eyebrow>
          <ul className="mt-2 list-disc space-y-1 pl-5 text-sm">
            <li>{a.never1}</li>
            <li>{a.never2}</li>
            <li>{a.never3}</li>
          </ul>
        </Card>
      </div>
    </div>
  );
}

/** The platform's avatar URL comes from its CDN and may expire (M11): fall back to the name's initial. */
function Avatar({ name, url }: { name: string | null; url: string | null }) {
  const [failed, setFailed] = useState(false);
  const initial = (name ?? "T").trim().charAt(0).toUpperCase();
  if (!url || failed) {
    return <span className="grid size-10 shrink-0 place-items-center rounded-full border-2 border-pc-ink bg-pc-fixed font-semibold text-pc-on-fixed">{initial}</span>;
  }
  // eslint-disable-next-line @next/next/no-img-element -- loaded from the platform's own URL, never stored (C2)
  return <img src={url} alt="" referrerPolicy="no-referrer" onError={() => setFailed(true)} className="size-10 shrink-0 rounded-full border-2 border-pc-ink object-cover" />;
}
