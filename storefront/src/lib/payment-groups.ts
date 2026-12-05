import type { PaymentChannel } from "@/lib/payment-methods";

/** ADR-022 multi-gateway review addendum, decision 12: how active channels are grouped for display. */
export const CHANNEL_GROUPS: { key: string; label: string }[] = [
  { key: "fpx", label: "Online Banking (FPX)" },
  { key: "duitnow_qr", label: "DuitNow QR" },
  { key: "ewallet", label: "e-Wallet" },
  { key: "card", label: "Debit & Credit Card" },
];

export type ChannelGroup = { key: string; label: string; channels: PaymentChannel[] };

/** The active channels, grouped by kind, in display order; empty groups dropped. */
export function groupChannels(channels: PaymentChannel[]): ChannelGroup[] {
  return CHANNEL_GROUPS.map((group) => ({
    ...group,
    channels: channels.filter((c) => {
      const category = c.category.toLowerCase();
      return (
        category === group.key ||
        (group.key === "duitnow_qr" && (category === "dnqr" || c.channelCode.toLowerCase().includes("duitnow")))
      );
    }),
  })).filter((group) => group.channels.length > 0);
}
