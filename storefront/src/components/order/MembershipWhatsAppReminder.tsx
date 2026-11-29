"use client";

import { WhatsappLogo } from "@phosphor-icons/react/dist/ssr";
import { useSiteConfig } from "@/context/SiteConfigContext";
import { optInHref } from "@/lib/whatsapp";
import type { MembershipWhatsAppReminderState } from "@/lib/membership";

/**
 * ADR-068 2026-11-29 addendum, decisions 1, 6 and 21: the member opts in to
 * the WhatsApp renewal reminder by sending "MEMBER REMIND ON <host> <code>"
 * from their own WhatsApp, so we only message a number that wrote first.
 * Hidden when opting in isn't possible (switch off, ended) or there is no
 * OpenWA number.
 */
export default function MembershipWhatsAppReminder({ state }: { state: MembershipWhatsAppReminderState }) {
  const { branding } = useSiteConfig();

  if (!state.available) return null;

  if (state.on) {
    return (
      <section className="flex items-center gap-3 rounded-lg border-2 border-ink bg-surface-container-lowest p-4 text-sm neo-sm">
        <WhatsappLogo size={20} weight="fill" className="shrink-0 text-success" />
        WhatsApp reminder is on: we&apos;ll message you the day before your membership ends. Reply STOP any time to stop.
      </section>
    );
  }

  const href = state.optInCode ? optInHref(branding, "MEMBER REMIND ON", state.optInCode) : null;
  if (!href) return null;

  return (
    <section className="rounded-lg border-2 border-ink bg-surface-container-lowest p-4 neo-sm">
      <p className="text-sm">Get a WhatsApp reminder the day before your membership ends.</p>
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        className="mt-3 flex min-h-11 items-center justify-center gap-2 rounded-md border-2 border-ink bg-surface px-3 font-display text-[13px] font-bold uppercase tracking-wide"
      >
        <WhatsappLogo size={18} weight="fill" />
        Remind me on WhatsApp
      </a>
      <p className="mt-2 text-[11px] text-on-surface-variant">Tap, then send the message that opens. Reply STOP any time to stop.</p>
    </section>
  );
}
