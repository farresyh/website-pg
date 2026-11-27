"use client";

import { useEffect, useState } from "react";
import { WhatsappLogo } from "@phosphor-icons/react/dist/ssr";
import { useSiteConfig } from "@/context/SiteConfigContext";
import { getNightMarketEmailAlert, setNightMarketEmailAlert } from "@/lib/night-market";
import { withPrefill } from "@/lib/whatsapp";

/**
 * ADR-141 decision 26 (item 187 PR 4b): "tell me when it opens".
 * Email: a switch for the verified email. WhatsApp: the customer sends us
 * "NIGHT MARKET ON <this store's host>" from their own WhatsApp, so we only
 * ever message a number that wrote first (ADR-116 decision 5); the host
 * tells the backend which brand. Hidden without a support number.
 */
export default function NightMarketAlertsOptIn({ token }: { token: string | null }) {
  const { branding, supportHref } = useSiteConfig();
  const [email, setEmail] = useState<boolean | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!token) return;
    let cancelled = false;
    getNightMarketEmailAlert(token)
      .then((on) => {
        if (!cancelled) setEmail(on);
      })
      .catch(() => {
        if (!cancelled) setEmail(false);
      });
    return () => {
      cancelled = true;
    };
  }, [token]);

  async function toggle(next: boolean) {
    if (!token) return;
    setSaving(true);
    setError(null);
    try {
      setEmail(await setNightMarketEmailAlert(token, next));
    } catch {
      setError("Couldn't save that. Try again.");
    } finally {
      setSaving(false);
    }
  }

  const host = new URL(branding.canonicalOrigin).host;
  const whatsappHref = supportHref ? withPrefill(supportHref, `NIGHT MARKET ON ${host}`) : null;

  if (!token && !whatsappHref) return null;

  return (
    <div className="mt-5 rounded-lg border-2 border-ink bg-surface-container-lowest p-4 neo-sm">
      {token && (
        <label className="flex min-h-11 items-center gap-3 text-sm">
          <input
            type="checkbox"
            checked={email === true}
            disabled={email === null || saving}
            onChange={(e) => toggle(e.target.checked)}
            className="h-5 w-5 shrink-0 accent-primary"
          />
          Email me when Night Market opens
        </label>
      )}
      {whatsappHref && (
        <a
          href={whatsappHref}
          target="_blank"
          rel="noopener noreferrer"
          className="mt-2 flex min-h-11 items-center justify-center gap-2 rounded-md border-2 border-ink bg-surface px-3 font-display text-[13px] font-bold uppercase tracking-wide"
        >
          <WhatsappLogo size={18} weight="fill" />
          WhatsApp me when Night Market opens
        </a>
      )}
      <p className="mt-2 text-[11px] text-on-surface-variant">Reply STOP any time to stop.</p>
      {error && <p className="mt-1 text-xs text-danger">{error}</p>}
    </div>
  );
}
