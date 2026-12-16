import Button from "@/components/ui/Button";
import type { BuyerPromo } from "@/lib/track-order";
import { formatMoney } from "@/lib/money";


/** "Friday 8pm", in Malaysia time like the Night Market window itself. */
function opensLabel(iso: string): string {
  const parts = new Intl.DateTimeFormat("en-MY", {
    timeZone: "Asia/Kuala_Lumpur",
    weekday: "long",
    hour: "numeric",
    hour12: true,
  }).formatToParts(new Date(iso));
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? "";
  return `${get("weekday")} ${get("hour")}${get("dayPeriod").toLowerCase()}`;
}

/**
 * ADR-055 2026-12-08 addendum (item 150): Membership and Night Market on a
 * delivered Standard-price order. Every number is the backend's
 * (`BuyerPromo`), never client math (ORD-9).
 */
/** `membershipHref` is in the order's region: the status page has no prefix (ADR-154 PR 7b addendum, point 4). */
export default function BuyerPromoCard({ promo, membershipHref }: { promo: BuyerPromo; membershipHref: string }) {
  const { membership, night_market: nightMarket } = promo;

  return (
    <div className="flex flex-col gap-4 rounded-lg border-2 border-ink bg-secondary-container p-5 text-on-secondary-container neo">
      {membership && (
        <div>
          <p className="mb-1.5 font-display text-sm font-bold uppercase tracking-wide">Membership</p>
          {membership.saving_sen !== null && membership.member_price_sen !== null ? (
            <p className="text-[13.5px] leading-snug">
              A <span className="font-bold">{membership.plan_name}</span> member would have paid{" "}
              <span className="font-mono font-bold">{formatMoney(membership.member_price_sen)}</span> for this order, saving{" "}
              <span className="font-bold">{formatMoney(membership.saving_sen)}</span>.
            </p>
          ) : (
            <p className="text-[13.5px] leading-snug">
              Members save about <span className="font-bold">{membership.typical_saving_percent}%</span> on a typical top-up.
            </p>
          )}
          <p className="mt-1.5 text-[12.5px] opacity-80">
            From {formatMoney(membership.fee_from_sen)}/month. Already a member? Sign in before checkout.
          </p>
          <Button href={membershipHref} variant="outline" size="sm" className="mt-3 w-full">
            See Membership
          </Button>
        </div>
      )}
      {membership && nightMarket && <hr className="border-on-secondary-container/25" />}
      {nightMarket && (
        <div>
          <p className="mb-1.5 font-display text-sm font-bold uppercase tracking-wide">Night Market</p>
          <p className="text-[13.5px] leading-snug">
            {nightMarket.open || nightMarket.opens_at === null ? (
              <>
                <span className="font-bold">Open now.</span> Discount cards picked from what you usually buy.
              </>
            ) : (
              <>
                Opens <span className="font-bold">{opensLabel(nightMarket.opens_at)}</span>. Discount cards picked from what you
                usually buy.
              </>
            )}
          </p>
          <Button href="/night-market" variant="outline" size="sm" className="mt-3 w-full">
            {nightMarket.open ? "Open Night Market" : "Remind Me"}
          </Button>
        </div>
      )}
    </div>
  );
}
