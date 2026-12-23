"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { shortDate } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Badge, Button, Card, Eyebrow, Loading, Mono, Notice, PageTitle } from "@/components/clip/kit";
import { useClipSession } from "@/components/clip/useClipSession";
import { ClipApiError, connectTikTok, disconnectAccount, finishTikTokConnect, getAccounts, type ConnectedAccount } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 F11, PR 7, G9 (FigCraft v2 "05 Connected accounts"). TikTok connects through Login Kit
 * (Sandbox until App Review); TikTok's own screen sends the clipper back here with a one-time
 * `tiktok` code, which this tab finishes with its nonce (security review 2026-12-06), or an
 * `error` code. Removing warns first (2026-11-26 decision 5). YouTube opens after its audit (B2).
 */
export default function ClipAccountsPage() {
  const { locale, t } = useClip();
  const a = t.accounts;
  const session = useClipSession();
  const token = session?.token ?? null;
  const [accounts, setAccounts] = useState<ConnectedAccount[] | null>(null);
  const [max, setMax] = useState(3);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState<number | null>(null);

  const errors = a.errors as Record<string, string>;
  const load = useCallback(async () => {
    if (!token) return;
    try {
      const result = await getAccounts(token);
      setAccounts(result.accounts);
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
      const connect = params.get("tiktok");
      if (code || connect) window.history.replaceState(null, "", "/accounts");
      if (code) setError(errors[code] ?? a.errors.connect_failed);
      if (!connect) return;
      try {
        await finishTikTokConnect(token, connect);
        setNotice(a.justConnected);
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

  async function connect() {
    if (!token) return;
    setBusy(true);
    setError(null);
    try {
      window.location.assign((await connectTikTok(token)).url);
    } catch (err) {
      setError(err instanceof ClipApiError && err.reason ? (errors[err.reason] ?? a.errors.connect_failed) : t.common.networkError);
      setBusy(false);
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
  const tiktok = (accounts ?? []).filter((acc) => acc.platform === "tiktok");

  return (
    <div className="space-y-8">
      <PageTitle title={t.nav.accounts} lead={a.lead} />
      {error && <Notice tone="danger">{error}</Notice>}
      {notice && !error && <Notice tone="success">{notice}</Notice>}

      <div className="grid gap-6 lg:grid-cols-2">
        <Card className="p-5 md:p-6">
          <div className="flex items-center justify-between gap-3">
            <h2 className="font-pc-display text-xl font-semibold">TikTok</h2>
            <Mono className="text-sm text-pc-muted">{fill(a.countOf, { n: tiktok.length, max })}</Mono>
          </div>
          <ul className="mt-4 space-y-3">
            {tiktok.map((acc) => (
              <li key={acc.id} className="rounded-[8px] border-2 border-pc-ink bg-pc-card p-3">
                <div className="flex items-center gap-3">
                  <Avatar name={acc.display_name} url={acc.avatar_url} />
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-semibold">{acc.display_name ?? "TikTok"}</p>
                    <Mono className="text-xs text-pc-muted">{fill(a.connectedOn, { date: shortDate(acc.connected_at, locale) })}</Mono>
                  </div>
                  {acc.needs_reconnect ? <Badge kind="held">{a.reconnect}</Badge> : <Badge kind="counting">{a.verified}</Badge>}
                </div>
                {acc.needs_reconnect && <p className="mt-2 text-sm text-pc-muted">{a.needsReconnect}</p>}
                {confirming === acc.id ? (
                  <div className="mt-3 space-y-3 rounded-[8px] border-2 border-pc-danger bg-pc-danger-container p-4">
                    <p className="font-semibold text-pc-danger">{fill(a.removeTitle, { name: acc.display_name ?? "TikTok" })}</p>
                    <p className="text-sm">{a.confirmText}</p>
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
                      <Button variant="primary" onClick={connect} disabled={busy}>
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
            {tiktok.length === 0 && <li className="text-sm text-pc-muted">{a.none}</li>}
          </ul>
          {tiktok.length < max && (
            <button
              type="button"
              onClick={connect}
              disabled={busy}
              className="mt-4 flex w-full items-center justify-center rounded-[8px] border-2 border-dashed border-pc-ink bg-pc-low px-4 py-4 text-sm font-semibold hover:bg-pc-container disabled:opacity-60"
            >
              + {busy ? a.connecting : a.connectTikTok}
            </button>
          )}
        </Card>

        <Card className="p-5 md:p-6">
          <h2 className="font-pc-display text-xl font-semibold">{a.youtubeTitle}</h2>
          <p className="mt-4 rounded-[8px] border-2 border-dashed border-pc-outline bg-pc-low p-4 text-sm text-pc-muted">{a.youtubeSoon}</p>
        </Card>
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <Card className="p-5 md:p-6">
          <Eyebrow>{a.seeTitle}</Eyebrow>
          <p className="mt-2 text-sm">{a.see}</p>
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

/** TikTok's avatar URL comes from its CDN and may expire (M11): fall back to the name's initial. */
function Avatar({ name, url }: { name: string | null; url: string | null }) {
  const [failed, setFailed] = useState(false);
  const initial = (name ?? "T").trim().charAt(0).toUpperCase();
  if (!url || failed) {
    return <span className="grid size-10 shrink-0 place-items-center rounded-full border-2 border-pc-ink bg-pc-fixed font-semibold text-pc-on-fixed">{initial}</span>;
  }
  // eslint-disable-next-line @next/next/no-img-element -- loaded from TikTok's own URL, never stored (C2)
  return <img src={url} alt="" referrerPolicy="no-referrer" onError={() => setFailed(true)} className="size-10 shrink-0 rounded-full border-2 border-pc-ink object-cover" />;
}
