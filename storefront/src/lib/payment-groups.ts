import type { PaymentChannel } from "@/lib/payment-methods";
import { formatMoney } from "./money.ts";

export type ChannelGroup = { key: string; label: string; channels: PaymentChannel[] };

/**
 * The active channels, grouped by category in the order the catalog sends
 * them, each group named by the backend (ADR-022 2026-12-11 PayLater
 * addendum, decision 10). No list of categories lives here: a new one shows
 * up as its own group with no storefront change.
 */
export function groupChannels(channels: PaymentChannel[]): ChannelGroup[] {
  const groups: ChannelGroup[] = [];
  for (const channel of channels) {
    const group = groups.find((g) => g.key === channel.category);
    if (group) group.channels.push(channel);
    else groups.push({ key: channel.category, label: channel.categoryLabel, channels: [channel] });
  }
  return groups;
}

/** Which offered method takes this order, by channel code, from the totals preview's `methods`. */
export type MethodFits = Record<string, boolean>;

export function methodFits(methods: { channel_code: string; fits: boolean }[]): MethodFits {
  return Object.fromEntries(methods.map((m) => [m.channel_code, m.fits]));
}

/**
 * Decisions 6–9 and ADR-154 PR 7b addendum, point 14: the server says whether
 * a method takes this order (minimum and maximum, after every discount); the
 * storefront computes no limit. Unknown yet (null, or a method the preview
 * did not list) fits; the backend refuses regardless.
 */
export function channelFits(channel: PaymentChannel, fits: MethodFits | null): boolean {
  return fits?.[channel.channelCode] ?? true;
}

/** Point 14: when no method takes the order, the smallest minimum among them, for "Minimum S$x". */
export function noMethodFits(channels: PaymentChannel[], fits: MethodFits | null): PaymentChannel | null {
  if (fits === null || channels.length === 0 || channels.some((c) => channelFits(c, fits))) return null;
  return channels.reduce((low, c) => (c.minOrderMinor < low.minOrderMinor ? c : low));
}

/** What the customer is told when their total drops under the method they had picked. */
export function belowMinimumNote(channel: PaymentChannel): string {
  return `${channel.label} needs at least ${formatMoney(channel.minOrderMinor, channel.currency)} after discounts, so it was unselected. Please choose another method.`;
}
