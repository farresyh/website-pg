"use client";

import { useCallback, useEffect, useState } from "react";
import { useClip } from "@/components/clip/ClipLocale";
import { useClipSession } from "@/components/clip/useClipSession";
import { Badge, ErrorNote, Panel } from "@/components/composites";
import { Button } from "@/components/ui/button";
import { ClipApiError, connectTikTok, disconnectAccount, getAccounts, type ConnectedAccount } from "@/lib/clip/api";

/**
 * ADR-148 F11, PR 7: connected accounts. TikTok connects through Login Kit (Sandbox until App
 * Review); TikTok's own screen sends the clipper back here with `connected` or an `error` code.
 * Disconnecting warns first (2026-11-26 decision 5): TikTok data goes at once, and an unpaid clip
 * loses its view figure. The full page design lands with PR 8.
 */
export default function ClipAccountsPage() {
  const { t } = useClip();
  const session = useClipSession();
  const token = session?.token ?? null;
  const [accounts, setAccounts] = useState<ConnectedAccount[] | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState<number | null>(null);

  const errors = t.accounts.errors as Record<string, string>;
  const load = useCallback(async () => {
    if (!token) return;
    try {
      setAccounts((await getAccounts(token)).accounts);
    } catch {
      setError(t.common.networkError);
    }
  }, [token, t]);

  useEffect(() => {
    (async () => {
      const params = new URLSearchParams(window.location.search);
      const code = params.get("error");
      if (code) setError(errors[code] ?? t.accounts.errors.connect_failed);
      if (params.get("connected") === "tiktok") setNotice(t.accounts.justConnected);
      if (code || params.has("connected")) window.history.replaceState(null, "", "/accounts");
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- read the return codes once
  }, []);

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
      setError(err instanceof ClipApiError && err.reason ? (errors[err.reason] ?? t.accounts.errors.connect_failed) : t.common.networkError);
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
      setNotice(t.accounts.disconnected);
      await load();
    } catch {
      setError(t.common.networkError);
    } finally {
      setBusy(false);
    }
  }

  if (accounts === null && !error) return <p className="text-sm text-ink-muted">{t.common.loading}</p>;
  const tiktok = (accounts ?? []).filter((a) => a.platform === "tiktok");

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{t.nav.accounts}</h1>
        <p className="mt-2 text-sm text-ink-muted">{t.accounts.lead}</p>
      </div>
      {error && <ErrorNote message={error} />}
      {notice && !error && (
        <p role="status" className="rounded-lg border border-border bg-surface px-4 py-3 text-sm text-ink">
          {notice}
        </p>
      )}

      <Panel title="TikTok">
        <ul className="divide-y divide-border">
          {tiktok.length === 0 && <li className="p-5 text-sm text-ink-muted">{t.accounts.none}</li>}
          {tiktok.map((account) => (
            <li key={account.id} className="space-y-3 p-5">
              <div className="flex items-center gap-3">
                <Avatar name={account.display_name} url={account.avatar_url} />
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-semibold text-ink">{account.display_name ?? "TikTok"}</p>
                  {account.needs_reconnect && <Badge tone="warning">{t.accounts.reconnect}</Badge>}
                </div>
                {account.needs_reconnect ? (
                  <Button type="button" onClick={connect} disabled={busy}>
                    {t.accounts.reconnect}
                  </Button>
                ) : (
                  confirming !== account.id && (
                    <Button type="button" variant="outlined" onClick={() => setConfirming(account.id)} disabled={busy}>
                      {t.accounts.disconnect}
                    </Button>
                  )
                )}
              </div>
              {account.needs_reconnect && <p className="text-sm text-ink-muted">{t.accounts.needsReconnect}</p>}
              {confirming === account.id && (
                <div className="space-y-3 rounded-lg border border-border p-4">
                  <p className="text-sm font-semibold text-ink">{t.accounts.confirmTitle}</p>
                  <p className="text-sm text-ink-muted">{t.accounts.confirmText}</p>
                  <div className="flex flex-wrap gap-2">
                    <Button type="button" severity="danger" onClick={() => disconnect(account.id)} disabled={busy}>
                      {t.accounts.confirm}
                    </Button>
                    <Button type="button" variant="text" onClick={() => setConfirming(null)} disabled={busy}>
                      {t.accounts.cancel}
                    </Button>
                  </div>
                </div>
              )}
            </li>
          ))}
        </ul>
        <div className="border-t border-border p-5">
          <Button type="button" onClick={connect} disabled={busy}>
            {busy ? t.accounts.connecting : t.accounts.connectTikTok}
          </Button>
        </div>
      </Panel>

      <Panel title={t.accounts.seeTitle}>
        <p className="p-5 text-sm text-ink-muted">{t.accounts.see}</p>
      </Panel>
      <p className="text-sm text-ink-muted">{t.accounts.youtubeSoon}</p>
    </div>
  );
}

/** TikTok's avatar URL comes from its CDN and may expire (M11): fall back to the name's initial. */
function Avatar({ name, url }: { name: string | null; url: string | null }) {
  const [failed, setFailed] = useState(false);
  const initial = (name ?? "T").trim().charAt(0).toUpperCase();
  if (!url || failed) {
    return <span className="grid size-10 shrink-0 place-items-center rounded-full bg-surface text-sm font-semibold text-ink-muted">{initial}</span>;
  }
  // eslint-disable-next-line @next/next/no-img-element -- loaded from TikTok's own URL, never stored (C2)
  return <img src={url} alt="" referrerPolicy="no-referrer" onError={() => setFailed(true)} className="size-10 shrink-0 rounded-full object-cover" />;
}
