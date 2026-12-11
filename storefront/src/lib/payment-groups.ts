import type { PaymentChannel } from "@/lib/payment-methods";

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

/**
 * Decisions 6–9: whether a method takes this fee base (the price after every
 * discount, before the fee, from the totals preview). Unknown yet (null) or a
 * full voucher cover (0) always fits; the backend refuses regardless.
 */
export function channelFits(channel: PaymentChannel, feeBaseSen: number | null): boolean {
  return feeBaseSen === null || feeBaseSen === 0 || feeBaseSen >= channel.minOrderSen;
}

export const rm = (sen: number) => `RM${(sen / 100).toFixed(2)}`;

/** What the customer is told when their total drops under the method they had picked. */
export function belowMinimumNote(channel: PaymentChannel): string {
  return `${channel.label} needs at least ${rm(channel.minOrderSen)} after discounts, so it was unselected. Please choose another method.`;
}
