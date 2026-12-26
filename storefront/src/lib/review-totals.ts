import type { GamePackage } from "./catalog";
import type { CheckoutTotalPreview } from "./checkout";
import type { Money } from "./money";

export interface ReviewTotalsInput {
  pkg: Pick<GamePackage, "price" | "memberPrice" | "memberPricePersonalized">;
  /** The server's breakdown; null while it loads or after it failed. */
  preview: CheckoutTotalPreview | null;
  /** What the applied voucher's own check said it takes off; 0 without one. */
  voucherDiscountMinor: number;
  promoCode: string | null;
  nightMarket: boolean;
  /** An active paying member, any tier. */
  isMember: boolean;
  quotaRemaining: Money | null;
}

/**
 * What Order Review shows for the price. Display only: the charge is always
 * priced by the server (ORD-9). The server's `preview` is the truth once it
 * lands; until then the package's own price stands in, without a fee.
 *
 * Every amount is in minor units of one currency, the one charged: the
 * preview's, else the package's (ADR-154 2026-12-14 4c addendum).
 */
export function reviewTotals({ pkg, preview, voucherDiscountMinor, promoCode, nightMarket, isMember, quotaRemaining }: ReviewTotalsInput) {
  // `memberPrice` is payable only when the backend marked it as this member's
  // own tier (CatalogController::publicPackage()). Otherwise it is the "best
  // tier" anchor and would misstate what a guest is charged (2026-08-30).
  const ownMemberPrice = pkg.memberPricePersonalized === true && pkg.memberPrice != null ? pkg.memberPrice.minor : null;
  const fallbackBase = ownMemberPrice ?? pkg.price.minor;

  const packagePrice = preview ? preview.selling_price_money.minor : fallbackBase;
  // The catalog's flag doesn't know whether quota held at checkout, so the
  // preview decides once it is there: an order that fell back to the standard
  // price must not be labelled "Member Price".
  const chargedAsMember = preview ? preview.member_discount_percent !== null : ownMemberPrice !== null;
  // ADR-118 V4: the customer sees the amount saved, never the percentage.
  const promoSaved = preview && promoCode ? preview.promo_discount_money.minor : 0;

  return {
    currency: preview?.final_amount_money?.currency ?? pkg.price.currency,
    packagePrice,
    transactionFee: preview ? preview.transaction_fee_money.minor : null,
    voucherDiscount: preview ? preview.voucher_discount_money.minor : voucherDiscountMinor,
    promoSaved,
    nightMarketSaved: preview && nightMarket ? preview.night_market_saving_money.minor : 0,
    payable: preview ? preview.final_amount_money.minor : Math.max(0, fallbackBase - voucherDiscountMinor),
    chargedAsMember,
    /**
     * Quota transparency (2026-09-20): for a member, no member discount means
     * no quota is left (`OrderPricingResolver::resolveMember()`; a short quota
     * still gets its share). Never said from a price that isn't the server's.
     */
    quotaUsedUp: isMember && promoCode === null && preview !== null && preview.member_discount_percent === null,
    /** ADR-027 2026-12-07 addendum: a member price above the quota left is a partial one (a full one never exceeds it). */
    memberPriceStopsAtQuota:
      chargedAsMember && promoCode === null && preview !== null && quotaRemaining != null && packagePrice > quotaRemaining.minor,
    /**
     * ADR-118 decision 4, the founder's option (a): a promo prices at the
     * standard price, never on top of a member's. When the member's own price
     * is lower, say so, so they can remove the code.
     */
    memberPriceBeatsPromo:
      isMember && promoSaved > 0 && ownMemberPrice !== null && ownMemberPrice < packagePrice - promoSaved,
  };
}

export type ReviewTotals = ReturnType<typeof reviewTotals>;
