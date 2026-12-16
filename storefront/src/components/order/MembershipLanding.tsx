"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import Image from "next/image";
import RegionLink from "@/components/RegionLink";
import { ArrowDown, ArrowRight, ArrowUp, CaretDown, Check, Diamond, Star } from "@phosphor-icons/react/dist/ssr";
import type { MembershipOffer, MembershipOfferPlan, MembershipReward } from "@/lib/membership";
import { comparePlans, perDayCeilingSen, rewardAmount, SPEND_DEFAULT_RM, SPEND_PICKS_RM, type PlanEstimate } from "@/lib/membership-calculator";
import Button from "@/components/ui/Button";
import { currencySymbol, formatIn, formatMoney, toMinor } from "@/lib/money";

/**
 * The signed-out /membership page, v3.1 (2026-12-07 design handoff). One
 * look: a per-day price, three facts, one comparison with a column per
 * pass, then the steps. Every number comes from the offer endpoint; the
 * copy states the real rules (ADR-027, ADR-068): 30 days paid once, no
 * auto-renewal, and the member price on up to each pass's quota.
 */
export default function MembershipLanding({ offer, onSignIn }: { offer: MembershipOffer; onSignIn: (planId: number | null) => void }) {
  const [spendRm, setSpendRm] = useState(SPEND_DEFAULT_RM);
  const [ownAmount, setOwnAmount] = useState(false);
  const { estimates, best } = useMemo(() => comparePlans(offer.plans, spendRm), [offer.plans, spendRm]);
  const cheapest = offer.plans.reduce<MembershipOfferPlan | null>((low, plan) => (low === null || plan.fee.minor < low.fee.minor ? plan : low), null);

  const heroCtaRef = useRef<HTMLAnchorElement>(null);
  const compareRef = useRef<HTMLElement>(null);
  const finalCtaRef = useRef<HTMLElement>(null);
  const [heroGone, setHeroGone] = useState(false);
  const [compareInView, setCompareInView] = useState(false);
  const [reachedEnd, setReachedEnd] = useState(false);

  // Mobile sticky bar: once the hero's button has scrolled up out of view,
  // not while the comparison is on screen, and never from the final call to
  // action on (its huge top margin counts "scrolled past" as reached).
  useEffect(() => {
    const hero = new IntersectionObserver(([e]) => setHeroGone(!e.isIntersecting && e.boundingClientRect.top < 0));
    // The comparison counts only while it crosses the middle of the screen, not its last line at the top.
    const compare = new IntersectionObserver(([e]) => setCompareInView(e.isIntersecting), { rootMargin: "-40% 0px -40% 0px" });
    const end = new IntersectionObserver(([e]) => setReachedEnd(e.isIntersecting), { rootMargin: "100000px 0px 0px 0px" });
    if (heroCtaRef.current) hero.observe(heroCtaRef.current);
    if (compareRef.current) compare.observe(compareRef.current);
    if (finalCtaRef.current) end.observe(finalCtaRef.current);
    return () => {
      hero.disconnect();
      compare.disconnect();
      end.disconnect();
    };
  }, []);

  if (cheapest === null) return null;
  // The page's copy counts sen: it is Malaysia's until PR 7 routes /sg and /ph.
  const perDaySen = Math.round(cheapest.fee.minor / 30);

  return (
    <div className="mx-auto flex max-w-[1200px] flex-col gap-14 px-4 py-6 lg:gap-24 lg:py-14">
      <section className="grid gap-8 lg:grid-cols-[1fr_490px] lg:items-center lg:gap-14">
        <div className="flex flex-col items-start gap-5">
          <span className="rounded-md border-2 border-ink bg-warning px-3 py-1 font-display text-xs font-bold uppercase tracking-[0.08em] text-on-warning">
            Pekan Pass · Membership
          </span>
          <h1 className="font-display text-[36px] font-bold uppercase leading-[1.05] tracking-tight lg:text-[52px]">
            Under {perDayCeilingSen(cheapest.fee.minor)} sen a day. Every top-up costs less.
          </h1>
          <p className="max-w-[540px] text-[15px] leading-normal text-on-surface-variant lg:text-lg">
            Pay once and member prices show up at checkout. Like a Weekly Pass in your game, but for all your top-ups.
          </p>

          <ol className="grid w-full grid-cols-3 gap-2 lg:flex lg:items-center lg:gap-3">
            <HeroTile step="1 · Pay once" value={cheapest.fee.display} note={`+ ~${cheapest.lowestCharge.minor - cheapest.fee.minor} sen fee`} />
            <ArrowRight size={20} weight="bold" aria-hidden className="hidden shrink-0 lg:block" />
            <HeroTile step="2 · Active" value="30 DAYS" note="No auto-renew" />
            <ArrowRight size={20} weight="bold" aria-hidden className="hidden shrink-0 lg:block" />
            <HeroTile step="3 · Every top-up" value={`-${cheapest.realSavingsPercent ?? 0}%`} note="Member price" highlight />
          </ol>

          <div className="flex w-full flex-col items-center gap-3 lg:flex-row lg:gap-6">
            <a
              ref={heroCtaRef}
              href="#compare"
              className="flex min-h-12 w-full items-center justify-center gap-2 rounded-md border-2 border-ink bg-primary px-6 py-3 font-display text-[15px] font-bold uppercase tracking-wide text-on-primary neo neo-hover transition-all lg:w-auto"
            >
              See how much you save <ArrowDown size={16} weight="bold" />
            </a>
            <button type="button" onClick={() => onSignIn(null)} className="min-h-11 text-sm font-semibold text-on-surface underline underline-offset-2">
              Already a member? Sign in
            </button>
          </div>
        </div>

        <div className="relative hidden h-[440px] overflow-hidden rounded-lg border-2 border-ink bg-primary-fixed neo-lg lg:block">
          {offer.isPrimaryBrand && (
            <Image src="/images/membership/mascot-pointing.png" alt="" width={397} height={760} priority className="absolute -bottom-3 left-10 h-[430px] w-auto" />
          )}
          <p className="absolute right-6 top-6 flex size-28 rotate-12 items-center justify-center rounded-full border-2 border-ink bg-warning text-center font-display text-base font-bold uppercase leading-tight text-on-warning neo-sm">
            30-day
            <br />
            pass
          </p>
          <div className="absolute bottom-6 right-6 w-[230px] rounded-lg border-2 border-ink bg-surface-container-lowest p-3.5 text-sm neo-sm">
            <p className="font-display text-[11px] font-bold uppercase tracking-wide">{cheapest.name}, per day</p>
            <p className="mt-1.5 flex justify-between text-on-surface-variant">
              Pay once <span className="font-mono">{cheapest.fee.display}</span>
            </p>
            <p className="flex justify-between font-semibold">
              Active <span className="font-mono text-primary-on-surface">30 days</span>
            </p>
            <p className="mt-2 inline-block rounded-full bg-tertiary px-2.5 py-0.5 font-display text-[11px] font-bold uppercase text-on-tertiary">≈ {perDaySen} sen a day</p>
          </div>
        </div>
      </section>

      <section id="compare" ref={compareRef} className="scroll-mt-32">
        <h2 className="font-display text-[28px] font-bold uppercase leading-tight tracking-tight lg:text-[40px]">How much do you save?</h2>

        <div className="mt-5 flex flex-wrap items-center gap-2.5">
          <span className="w-full text-[15px] font-semibold lg:mr-2 lg:w-auto">I top up per month:</span>
          {SPEND_PICKS_RM.map((pick) => (
            <button
              key={pick}
              type="button"
              aria-pressed={!ownAmount && pick === spendRm}
              onClick={() => {
                setOwnAmount(false);
                setSpendRm(pick);
              }}
              className={`min-h-11 min-w-24 rounded-md border-2 border-ink px-4 font-mono text-lg font-bold ${
                !ownAmount && pick === spendRm ? "bg-nav text-on-nav neo-sm" : "bg-surface-container-lowest text-on-surface"
              }`}
            >
              {formatMoney(toMinor(pick), "MYR", { compact: true })}
            </button>
          ))}
          {ownAmount && (
            <label className="flex min-h-11 items-center gap-1 rounded-md border-2 border-ink bg-surface-container-lowest px-3 font-mono text-lg font-bold neo-sm">
              {currencySymbol()}
              <input
                type="number"
                inputMode="numeric"
                min={1}
                max={10000}
                autoFocus
                value={spendRm}
                onChange={(e) => setSpendRm(Math.min(10000, Math.max(0, Number(e.target.value) || 0)))}
                aria-label={`Your monthly top-up in ${currencySymbol()}`}
                className="w-24 bg-transparent outline-none"
              />
            </label>
          )}
        </div>

        <p className="mt-4 inline-block rounded-md border-2 border-ink bg-warning/25 px-4 py-2 text-[15px] font-semibold">
          {best ? `Top up ${formatMoney(toMinor(spendRm), "MYR", { compact: true })} a month? ${best.plan.name} saves the most.` : `Top up ${formatMoney(toMinor(spendRm), "MYR", { compact: true })} a month? You don't need a pass yet.`}
        </p>

        <div className="mt-6 grid gap-5 lg:grid-cols-3">
          <Column
            title="No pass"
            description="Regular price"
            paidRm={spendRm}
            note="No pass fee"
            saving={
              best === null ? <SavingBox label={`${formatMoney(0, "MYR", { compact: true })} pass fee`} sub="Top up as usual for now" highlight /> : <SavingBox label={`Save ${formatMoney(0)}`} sub="Regular price every time" muted />
            }
            action={
              <Button href="/" variant={best === null ? "primary" : "outline"} className="w-full justify-center">
                Continue without a pass
              </Button>
            }
            isBest={best === null}
          />
          {estimates.map((estimate) => (
            <PlanColumn key={estimate.plan.id} estimate={estimate} spendRm={spendRm} isBest={estimate === best} reward={offer.reward} onChoose={() => onSignIn(estimate.plan.id)} />
          ))}
        </div>

        <div className="mt-4 flex flex-col gap-2 text-[13px] text-on-surface-variant lg:flex-row lg:items-start lg:justify-between lg:gap-8">
          <p>Example only. Uses today&apos;s member prices and the lowest payment fee; free items are counted in one game&apos;s own packages at the regular price. Your real total shows at checkout.</p>
          <button
            type="button"
            onClick={() => setOwnAmount(true)}
            className="min-h-11 shrink-0 self-start text-left font-semibold text-primary-on-surface underline underline-offset-2 lg:min-h-0"
          >
            Work it out yourself →
          </button>
        </div>
      </section>

      <section>
        <h2 className="font-display text-[28px] font-bold uppercase leading-tight tracking-tight lg:text-[40px]">Get it in 3 steps</h2>
        <ol className="mt-5 grid gap-4 lg:grid-cols-3 lg:gap-6">
          {[
            ["Choose a pass", offer.plans.map((plan) => plan.name).join(" or ") + "."],
            ["Sign in with email", "We send you a code. No password."],
            ["Pay once, save right away", "Member prices show up at checkout."],
          ].map(([title, body], index) => (
            <li key={title} className="flex items-center gap-4 rounded-lg border-2 border-ink bg-surface-container-lowest p-5">
              <span className="flex size-11 shrink-0 items-center justify-center rounded-full border-2 border-ink bg-secondary-container font-display text-lg font-bold text-on-secondary-container">
                {index + 1}
              </span>
              <div>
                <p className="font-display text-[17px] font-bold">{title}</p>
                <p className="text-sm leading-normal text-on-surface-variant">{body}</p>
              </div>
            </li>
          ))}
        </ol>
      </section>

      <section>
        <ul className="grid gap-4 lg:grid-cols-3 lg:gap-6">
          {[
            ["Pay once only", "No hidden monthly charges."],
            ["No auto-renew", "After 30 days, you decide whether to renew."],
            ["No password", "Sign in with a code we email you."],
          ].map(([title, body]) => (
            <li key={title} className="rounded-lg border-2 border-ink bg-nav p-6 text-on-nav neo">
              <p className="flex items-center gap-2 font-display text-xl font-bold uppercase">
                <Check size={20} weight="bold" className="text-warning" /> {title}
              </p>
              <p className="mt-1 text-[15px]">{body}</p>
            </li>
          ))}
        </ul>

        <details id="faq" className="group mt-5">
          <summary className="flex min-h-11 cursor-pointer list-none items-center gap-1 text-[15px] font-semibold text-primary-on-surface underline underline-offset-2">
            More questions? Refunds, which games, when the limit runs out
            <CaretDown size={14} weight="bold" className="shrink-0 transition-transform group-open:rotate-180" />
          </summary>
          <div className="mt-3 flex flex-col gap-3">
            {faqs(offer.plans).map(({ question, answer }) => (
              <div key={question} className="rounded-lg border-2 border-ink bg-surface-container-lowest p-4 lg:p-5">
                <p className="font-display text-[15px] font-bold">{question}</p>
                <p className="mt-1.5 text-sm leading-relaxed text-on-surface-variant">{answer}</p>
              </div>
            ))}
          </div>
        </details>
      </section>

      <section ref={finalCtaRef} className="flex flex-col gap-5 rounded-lg border-2 border-ink bg-primary p-6 text-on-primary neo lg:flex-row lg:items-center lg:justify-between lg:p-10">
        <div>
          <p className="font-display text-[32px] font-bold uppercase leading-tight tracking-tight lg:text-[40px]">Ready to pay less?</p>
          <p className="mt-1 text-[15px] lg:text-lg">Pay once, save on every top-up for 30 days.</p>
        </div>
        <a href="#compare" className={FINAL_BUTTON_CLASS}>
          Choose a pass <ArrowUp size={16} weight="bold" />
        </a>
      </section>

      {heroGone && !compareInView && !reachedEnd && (
        <div className="fixed inset-x-4 bottom-[calc(6rem+env(safe-area-inset-bottom))] z-40 lg:hidden">
          <Button href="#compare" className="w-full justify-center">
            Choose a pass · from {cheapest.fee.display}
          </Button>
        </div>
      )}
    </div>
  );
}

const FINAL_BUTTON_CLASS =
  "flex min-h-12 shrink-0 items-center justify-center gap-2 rounded-md border-2 border-ink bg-warning px-7 py-3 font-display text-[15px] font-bold uppercase tracking-wide text-on-warning neo-sm";

function HeroTile({ step, value, note, highlight = false }: { step: string; value: string; note: string; highlight?: boolean }) {
  return (
    <li className={`flex flex-col rounded-lg border-2 border-ink p-2.5 neo-sm lg:min-w-[150px] lg:p-3.5 ${highlight ? "bg-warning text-on-warning" : "bg-surface-container-lowest"}`}>
      <span className="font-display text-[10px] font-bold uppercase tracking-wide">{step}</span>
      <span className="mt-0.5 font-mono text-xl font-bold lg:text-[28px]">{value}</span>
      <span className={`text-[11px] lg:text-xs ${highlight ? "" : "text-on-surface-variant"}`}>{note}</span>
    </li>
  );
}

function SavingBox({ label, sub, muted = false, highlight = false }: { label: string; sub: React.ReactNode; muted?: boolean; highlight?: boolean }) {
  return (
    <div className={`rounded-md border-2 border-ink px-4 py-3 ${highlight ? "bg-warning/25" : "bg-surface-container"}`}>
      <p className={`font-display text-[26px] font-bold uppercase leading-tight ${muted ? "text-on-surface-variant" : ""}`}>{label}</p>
      <p className={`text-sm font-semibold ${highlight ? "text-on-surface" : "text-on-surface-variant"}`}>{sub}</p>
    </div>
  );
}

function Column({
  title,
  description,
  quota,
  regularRm,
  paidRm,
  note,
  saving,
  action,
  isBest,
}: {
  title: string;
  description: string;
  quota?: string;
  regularRm?: number;
  paidRm: number;
  note: string;
  saving: React.ReactNode;
  action: React.ReactNode;
  isBest: boolean;
}) {
  return (
    <div
      className={`relative flex flex-col gap-1 rounded-lg bg-surface-container-lowest p-6 ${
        isBest ? "border-[3px] border-ink shadow-[6px_6px_0_var(--color-primary)]" : "border-2 border-ink neo"
      }`}
    >
      {isBest && (
        <span className="absolute -top-3.5 left-5 flex items-center gap-1 rounded-sm border-2 border-ink bg-warning px-2 py-0.5 font-display text-[11px] font-bold uppercase tracking-wide text-on-warning">
          <Star size={11} weight="fill" /> Best for you
        </span>
      )}
      <p className="font-display text-xl font-bold uppercase">{title}</p>
      <p className="text-[15px] text-on-surface-variant">{description}</p>
      {quota && <p className="text-[13px] text-on-surface-variant">{quota}</p>}
      <p className="mt-2 font-display text-xs font-bold uppercase tracking-[0.08em] text-on-surface-variant">You pay</p>
      <p className="flex items-baseline gap-2.5">
        {regularRm !== undefined && <span className="font-mono text-base font-bold text-on-surface-variant line-through">{formatMoney(toMinor(regularRm), "MYR", { compact: true })}</span>}
        <span className="font-mono text-[38px] font-bold leading-tight">{formatMoney(toMinor(paidRm))}</span>
      </p>
      <p className="mb-3 text-[13px] text-on-surface-variant">{note}</p>
      {saving}
      <div className="mt-auto pt-3">{action}</div>
    </div>
  );
}

function PlanColumn({
  estimate,
  spendRm,
  isBest,
  reward,
  onChoose,
}: {
  estimate: PlanEstimate;
  spendRm: number;
  isBest: boolean;
  reward: MembershipReward | null;
  onChoose: () => void;
}) {
  const { plan, chargeRm, paidRm, breakEvenRm } = estimate;
  const savedRm = spendRm - paidRm;
  const free = savedRm > 0 && reward ? rewardAmount(reward, savedRm) : 0;

  return (
    <Column
      title={plan.name}
      description={`${plan.fee.display} · 30 days · -${plan.realSavingsPercent ?? 0}%`}
      quota={`Member price on up to ${formatIn(plan.quota.currency, plan.quota.minor, { compact: true })} of top-ups`}
      regularRm={savedRm > 0 ? spendRm : undefined}
      paidRm={paidRm}
      note={`Includes the ${formatMoney(toMinor(chargeRm))} pass`}
      saving={
        savedRm > 0 ? (
          <SavingBox
            label={`Save ${formatMoney(toMinor(savedRm))}`}
            sub={free > 0 ? <span className="flex items-center gap-1.5"><Diamond size={13} weight="fill" /> ≈ {free.toLocaleString("en-MY")} free {reward!.unit.toLowerCase()}</span> : "on top of the pass"}
            highlight={isBest}
          />
        ) : (
          <SavingBox label={`${formatMoney(toMinor(-savedRm))} more`} sub={breakEvenRm !== null ? `Pays off above ${formatMoney(toMinor(breakEvenRm), "MYR", { compact: true })} a month` : "Not worth it at this amount"} muted />
        )
      }
      action={
        <Button onClick={onChoose} variant={isBest ? "primary" : "outline"} className="w-full justify-center">
          Choose {plan.name}
        </Button>
      }
      isBest={isBest}
    />
  );
}

function faqs(plans: MembershipOfferPlan[]): { question: string; answer: React.ReactNode }[] {
  const limits = plans.map((plan) => `${formatIn(plan.quota.currency, plan.quota.minor, { compact: true })} with ${plan.name}`).join(" or ");

  return [
    {
      question: "How long does a pass last?",
      answer: `30 days from the day you join. In that time you get member prices on up to ${limits} of top-ups.`,
    },
    {
      question: "Will it charge me again?",
      answer: "No. You pay once for 30 days, by online banking or QR. We don't keep your card, and nothing renews by itself. We email you before it ends, so you can renew if you want to.",
    },
    {
      question: "Can I cancel?",
      answer: "There's nothing to cancel. If you don't renew, it just ends after 30 days.",
    },
    {
      question: "What happens when I reach my limit?",
      answer: "An order bigger than what's left of your limit gets the member discount on that part, and the rest is at the regular price. Once the limit is used up, you top up at the regular price until it fills up again.",
    },
    {
      question: "Does it work on every game?",
      answer: "It works on every game that shows a member price. Services like joki aren't included.",
    },
    {
      question: "Can I get a refund?",
      answer: (
        <>
          If your membership can&apos;t be switched on after you pay, we&apos;ll fix it or give you a store voucher for the fee. See our{" "}
          <RegionLink href="/refund-policy" className="font-semibold text-primary-on-surface underline underline-offset-2">
            Refund Policy
          </RegionLink>
          .
        </>
      ),
    },
    {
      question: "How is my email used?",
      answer: "We use it to send your sign-in code, receipts and renewal reminders, and to recognise you as a member at checkout.",
    },
  ];
}
