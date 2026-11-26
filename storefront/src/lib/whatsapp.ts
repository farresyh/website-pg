import type { Branding } from "@/lib/branding";

/**
 * ADR-116 decision 6 and its 2026-11-26 addendum: the one place a support
 * WhatsApp link is built. Every "contact support" entry point on every brand
 * (order page, bottom nav, Joki quote) opens the platform customer-support
 * number, the one OpenWA reads (`order_support_phone`); the brand's own
 * `support_phone` only when that is unset. `social_links.whatsapp` is never a
 * support route: it is the brand's own link (often a WhatsApp Channel) and
 * only the footer's social icon shows it.
 *
 * Returns null when no number is configured, so callers hide the entry point
 * rather than render a dead link.
 */
export function supportChatHref(branding: Pick<Branding, "orderSupportPhone" | "supportPhone">): string | null {
  for (const phone of [branding.orderSupportPhone, branding.supportPhone]) {
    const digits = phone?.replace(/\D/g, "") ?? "";
    if (digits.length > 0) return `https://wa.me/${digits}`;
  }
  return null;
}

/** The chat link with a message typed in for the customer. */
export function withPrefill(href: string, text: string): string {
  return `${href}${href.includes("?") ? "&" : "?"}text=${encodeURIComponent(text)}`;
}

// The brand is named for the staff reading the chat; the CS assistant never
// reads it from text (ADR-136 decisions 9 and 13). Only a link about one order
// may carry its order number: an order number opts the sender in.

export function supportGreeting(storeName: string): string {
  return `Salam support ${storeName}, saya perlukan bantuan.`;
}

export function jokiQuoteMessage(storeName: string): string {
  return `Salam support ${storeName}, saya nak quotation joki.`;
}
