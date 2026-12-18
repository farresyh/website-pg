import Image from "next/image";
import { LockSimple } from "@phosphor-icons/react/dist/ssr";
import { PaymentChannelIcon, markShowsName } from "@/components/icons/PaymentIcons";
import { type ChannelGroup } from "@/lib/payment-groups";
import fpxBanks from "@/lib/fpx-banks.json";

export { groupChannels, type ChannelGroup } from "@/lib/payment-groups";

/**
 * ADR-022 multi-gateway review addendum, decisions 11–12: one source for how
 * the storefront shows payment methods and the secure-payment note. Methods
 * run on more than one gateway, so no gateway's mark appears anywhere; only
 * the methods the catalog says are active are shown.
 */
/**
 * The marks for one group: FPX shows our own bank logos, every other kind its
 * channels' marks. `labelled` puts each channel's name beside its mark, for a
 * square or stacked mark that would sit alone in a wide plate (homepage); a
 * wordmark that already spells the name gets none.
 */
export function GroupMarks({ group, className = "h-6 w-auto", labelled = false }: { group: ChannelGroup; className?: string; labelled?: boolean }) {
  if (group.key === "fpx") {
    return (
      <>
        {fpxBanks.slice(0, 4).map((bank) => (
          <Image
            key={bank.code}
            src={`/images/banks/${bank.code.toLowerCase()}.webp`}
            alt={bank.name}
            width={240}
            height={96}
            unoptimized
            className={`${className} max-w-[64px] object-contain`}
          />
        ))}
      </>
    );
  }
  return (
    <>
      {group.channels.map((channel) =>
        labelled && !markShowsName(channel.methodKey, channel.category) ? (
          <span key={channel.channelCode} className="flex items-center gap-2.5">
            <PaymentChannelIcon methodKey={channel.methodKey} category={channel.category} className={className} />
            {/* The plate is white in every theme, so the name stays dark whatever the theme's ink is. */}
            <span className="font-display text-[15px] font-bold" style={{ color: "#19192f" }}>
              {channel.label}
            </span>
          </span>
        ) : (
          <PaymentChannelIcon key={channel.channelCode} methodKey={channel.methodKey} category={channel.category} className={className} />
        ),
      )}
    </>
  );
}

/** One line under every payment surface, naming no processor. */
export function SecurePaymentNote({ compact = false, className = "" }: { compact?: boolean; className?: string }) {
  return (
    <p className={`flex items-center gap-1.5 text-on-surface-variant ${compact ? "justify-center text-[11px]" : "text-xs"} ${className}`}>
      <LockSimple size={compact ? 12 : 14} weight="fill" className="shrink-0 text-on-surface" aria-hidden />
      {compact ? (
        <span>Secure payment in your own bank or e-wallet app</span>
      ) : (
        <span>
          <span className="font-semibold text-on-surface">Secure payment.</span> You pay in your own bank or e-wallet
          app; we never see your login or card details.
        </span>
      )}
    </p>
  );
}
