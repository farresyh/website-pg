import { ArrowRight, Crown } from "@phosphor-icons/react/dist/ssr";
import RegionLink from "@/components/RegionLink";
import ReviewRow from "@/components/order/ReviewRow";
import { formatIn, type Money } from "@/lib/money";
import type { ReviewTotals as Totals } from "@/lib/review-totals";

/** The review modal's price breakdown and what a member's quota did to it. The numbers are `reviewTotals()`. */
export default function ReviewTotals({
  totals,
  standardPrice,
  total,
  promoCode,
  voucherApplied,
  upsellPrice,
  quotaRemaining,
}: {
  totals: Totals;
  standardPrice: Money;
  /** The Total line as shown: an amount, or what stands in while there is none. */
  total: string;
  promoCode: string | null;
  voucherApplied: boolean;
  /** The top tier's price for this package, to promote membership with; null hides it (ADR-055). */
  upsellPrice: Money | null;
  quotaRemaining: Money | null;
}) {
  const { packagePrice, transactionFee, voucherDiscount, promoSaved, nightMarketSaved, chargedAsMember } = totals;
  const show = (minor: number) => formatIn(totals.currency, minor);

  return (
    <>
      <div className="mb-5 flex flex-col gap-1.5">
        {chargedAsMember && (
          <div className="flex items-center justify-between text-sm text-on-surface-variant">
            <span>Standard price</span>
            <span className="line-through">{standardPrice.display}</span>
          </div>
        )}
        {nightMarketSaved > 0 ? (
          <>
            <ReviewRow k="Package Price" v={show(packagePrice + nightMarketSaved)} />
            <Saving label="Night Market card" amount={show(-nightMarketSaved)} />
          </>
        ) : (
          <ReviewRow k={chargedAsMember ? "Member Price" : "Package Price"} v={show(packagePrice)} />
        )}
        {promoSaved > 0 && <Saving label={`Promo (${promoCode})`} amount={show(-promoSaved)} />}
        {!chargedAsMember && upsellPrice !== null && (
          <div className="flex min-h-[60px] items-center justify-between gap-3 rounded-lg border-2 border-ink bg-secondary-container px-3.5 py-2 text-on-secondary-container">
            <div className="flex items-center gap-2">
              <Crown size={16} weight="fill" className="shrink-0 text-on-secondary-container/70" />
              <div>
                <p className="text-[10px] font-bold uppercase tracking-wide text-on-secondary-container/70">
                  Members Pay
                </p>
                <p className="font-mono text-xl font-bold leading-tight">
                  {upsellPrice.display}
                </p>
              </div>
            </div>
            <RegionLink
              href="/membership"
              target="_blank"
              onClick={(e) => e.stopPropagation()}
              className="flex shrink-0 items-center gap-1 text-[11.5px] font-bold underline underline-offset-2"
            >
              Become a Member
              <ArrowRight size={11} weight="bold" />
            </RegionLink>
          </div>
        )}
        {transactionFee !== null && <ReviewRow k="Transaction Fee" v={show(transactionFee)} />}
        {voucherApplied && <Saving label="Voucher Discount" amount={show(-voucherDiscount)} />}
        <div className="flex items-center justify-between pt-1">
          <span className="text-base font-extrabold">Total</span>
          <span className="font-mono text-xl font-bold text-primary-on-surface">{total}</span>
        </div>
      </div>

      {totals.quotaUsedUp && (
        <QuotaNote>Your member quota for this cycle is used up, so this order is at the standard price.</QuotaNote>
      )}
      {totals.memberPriceStopsAtQuota && quotaRemaining && (
        <QuotaNote>
          Your member discount covers the first {quotaRemaining.display} of this order, the quota you have left this cycle.
        </QuotaNote>
      )}
    </>
  );
}

function Saving({ label, amount }: { label: string; amount: string }) {
  return (
    <div className="flex items-center justify-between text-sm text-primary-on-surface">
      <span>{label}</span>
      <span>{amount}</span>
    </div>
  );
}

function QuotaNote({ children }: { children: React.ReactNode }) {
  return (
    <p className="mx-6 mb-4 rounded-md border-2 border-ink bg-surface-container px-3 py-2 text-[12.5px] leading-relaxed text-on-surface-variant">
      {children}
    </p>
  );
}
