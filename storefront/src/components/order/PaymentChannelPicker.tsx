import Image from "next/image";
import { PaymentChannelIcon } from "@/components/icons/PaymentIcons";
import { groupChannels, SecurePaymentNote } from "@/components/payment/PaymentMarks";
import { channelFits, noMethodFits, type MethodFits } from "@/lib/payment-groups";
import type { PaymentChannel } from "@/lib/payment-methods";
import fpxBanks from "@/lib/fpx-banks.json";
import { formatMoney } from "@/lib/money";

/** The one FPX channel whose bank the customer picks on our page (ADR-130); FPX Business stays on CHIP's page. */
const FPX_CHANNEL = "fpx";

const TILE = "border-2 transition-all";
// Bank and wallet logos are drawn for a white background, so they sit on a
// white plate in every theme; the tile around it keeps the theme's state
// colours (same as the homepage payment cards).
const LOGO_PLATE = "flex w-full items-center justify-center rounded-sm bg-white px-1";
const tileState = (selected: boolean) =>
  selected ? "border-primary bg-primary-fixed neo-sm" : "border-ink bg-surface-container-lowest hover:bg-surface-container-low";

/**
 * ADR-130: the banks as logo tiles, so the customer goes straight to their
 * bank instead of choosing on CHIP's page. "Other bank" sends the same
 * request with no bank, so a bank missing from our list is never locked out.
 */
function FpxBankGrid({
  selected,
  bankCode,
  onSelect,
}: {
  selected: boolean;
  bankCode: string | null;
  onSelect: (bankCode: string | null) => void;
}) {
  return (
    <>
      <div className="grid grid-cols-4 gap-1.5 sm:grid-cols-6 sm:gap-2">
        {fpxBanks.map((bank) => (
          <button
            key={bank.code}
            type="button"
            aria-label={bank.name}
            aria-pressed={selected && bankCode === bank.code}
            title={bank.name}
            onClick={() => onSelect(bank.code)}
            className={`${TILE} flex h-10 items-stretch rounded-md p-1 ${tileState(selected && bankCode === bank.code)}`}
          >
            <span className={LOGO_PLATE}>
              <Image
                src={`/images/banks/${bank.code.toLowerCase()}.webp`}
                alt=""
                width={240}
                height={96}
                // Already small webp files: a trip through the image optimizer
                // adds nothing, and lazy loading left blank tiles while the
                // customer scrolled to them.
                unoptimized
                loading="eager"
                className="h-auto max-h-5 w-auto max-w-full object-contain"
              />
            </span>
          </button>
        ))}
      </div>
    </>
  );
}


/**
 * The payment method step, grouped by kind, with a security note.
 * Shared by the top-up order page and `/joki` (ADR-126 PR 5), moved out
 * of OrderForm unchanged.
 */
export default function PaymentChannelPicker({
  channels,
  selected,
  bankCode,
  onSelect,
  fits = null,
}: {
  channels: PaymentChannel[];
  selected: string | null;
  /** FPX only: the bank picked on our page, null for "Other bank". */
  bankCode: string | null;
  onSelect: (channelCode: string, bankCode?: string | null) => void;
  /**
   * ADR-022 2026-12-11 PayLater addendum, decision 9, and ADR-154 PR 7b
   * addendum, point 14: which method takes this order, from the totals
   * preview. One that doesn't is shown greyed with its minimum, never
   * hidden; null while unknown.
   */
  fits?: MethodFits | null;
}) {
  const none = noMethodFits(channels, fits);
  return (
    <>
      {channels.length === 0 && (
        <p role="status" className="mb-3 rounded-md border-2 border-ink bg-surface-container px-3 py-2 text-[13px] text-on-surface-variant">
          No payment method is available right now. Please try again in a while.
        </p>
      )}
      {none && (
        <p role="status" className="mb-3 rounded-md border-2 border-ink bg-surface-container px-3 py-2 text-[13px] text-on-surface-variant">
          This order is below every payment method&apos;s minimum ({formatMoney(none.minOrderMinor, none.currency)}). Please choose a bigger package.
        </p>
      )}
      {groupChannels(channels).map(({ channels: groupChannels, ...group }) => {
        // One channel in the group → the tile is its brand mark
        // alone (the group heading above already names the method,
        // and the mark carries the wordmark). Several channels →
        // keep the text so they stay tellable apart.
        const soloChannel = groupChannels.length === 1;
        // An empty list falls back to the plain FPX button.
        const bankGrid = fpxBanks.length > 0 && groupChannels.some((c) => c.channelCode === FPX_CHANNEL);
        const buttonChannels = bankGrid ? groupChannels.filter((c) => c.channelCode !== FPX_CHANNEL) : groupChannels;
        return (
          <div key={group.key} className="mb-3.5 last:mb-0">
            <p className="mb-2 font-display text-[11px] font-bold tracking-wide text-on-surface-variant uppercase">
              {group.label}
            </p>
            {bankGrid && (
              <div className={buttonChannels.length > 0 ? "mb-2" : undefined}>
                <FpxBankGrid
                  selected={selected === FPX_CHANNEL}
                  bankCode={bankCode}
                  onSelect={(code) => onSelect(FPX_CHANNEL, code)}
                />
              </div>
            )}
            <div className="flex flex-wrap gap-2">
              {buttonChannels.map((channel) => {
                const ok = channelFits(channel, fits);
                return (
                <button
                  key={channel.channelCode}
                  type="button"
                  disabled={!ok}
                  aria-describedby={ok ? undefined : `${channel.channelCode}-min`}
                  onClick={() => onSelect(channel.channelCode)}
                  className={`inline-flex min-h-11 items-center gap-2.5 rounded-md border-2 px-3.5 py-2 text-[13px] font-semibold transition-all ${
                    !ok
                      ? "cursor-not-allowed border-ink/30 bg-surface-container opacity-60"
                      : selected === channel.channelCode
                        ? "border-primary bg-primary-fixed neo-sm"
                        : "border-ink bg-surface-container-lowest hover:bg-surface-container-low"
                  }`}
                >
                  <span className="flex shrink-0 items-center rounded-sm bg-white p-1">
                    <PaymentChannelIcon
                      methodKey={channel.methodKey}
                      category={channel.category}
                      className={
                        soloChannel
                          ? "h-7 w-auto shrink-0"
                          : "h-4.5 w-auto shrink-0"
                      }
                    />
                  </span>
                  <span className={soloChannel ? "sr-only" : undefined}>
                    {channel.label}
                  </span>
                  {!ok && (
                    <span id={`${channel.channelCode}-min`} className="text-[11px] font-medium text-on-surface-variant">
                      Minimum {formatMoney(channel.minOrderMinor, channel.currency)}
                    </span>
                  )}
                </button>
                );
              })}
            </div>
          </div>
        );
      })}

      <SecurePaymentNote className="mt-4 rounded-md border-2 border-ink/15 bg-surface-container p-2.5" />
    </>
  );
}
