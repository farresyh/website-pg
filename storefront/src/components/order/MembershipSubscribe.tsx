"use client";

import { markCheckoutHere } from "@/lib/tracking/track";
import { useEffect, useMemo, useRef, useState } from "react";
import { ArrowRight, Check } from "@phosphor-icons/react/dist/ssr";
import { ApiError } from "@/lib/api-client";
import { getSubscribeOptions, subscribe, type SubscribeOptions, type SubscribePlan } from "@/lib/membership";
import { listPaymentChannels, type PaymentChannel } from "@/lib/payment-methods";
import PaymentChannelPicker from "@/components/order/PaymentChannelPicker";
import Button from "@/components/ui/Button";
import MembershipTransitionModal from "@/components/order/MembershipTransitionModal";
import PaymentsUnavailableNotice from "@/components/order/PaymentsUnavailableNotice";
import { formatIn, toMajor } from "@/lib/money";

const CTA_LABEL: Record<SubscribePlan["relation"], string> = {
  subscribe: "Subscribe",
  renew: "Renew",
  upgrade: "Upgrade",
  downgrade: "Downgrade",
};

/**
 * ADR-068 decisions 5/13 — the self-serve subscribe surface on
 * /membership. Verified-with-no-membership sees every tier as
 * "Subscribe"; an active member sees "Renew" on their tier and
 * "Upgrade" on a higher one. A "Downgrade" is shown but disabled with a
 * note (S5 — a paid mid-cycle downgrade has no clean meaning; let it
 * lapse instead).
 *
 * The higher-discount tier is the hero (ADR-027 decision 4's anchor
 * psychology): a "BEST VALUE" band, the loud cyan accent, the deeper
 * offset shadow, a lift, and the one filled CTA on the screen — so the
 * eye lands on it first even sitting on the right. On mobile it stacks
 * first. Picking a tier reveals the payment step, then POST
 * /api/membership/subscribe returns a CHIP checkout URL to redirect to;
 * the server sets the one return URL, /membership?checkout=return
 * (handled by MembershipClient).
 */
export default function MembershipSubscribe({
  token,
  paymentsEnabled = true,
  chosenPlanId = null,
  onChosenPlanRead,
}: {
  token: string;
  paymentsEnabled?: boolean;
  /** The plan picked on the signed-out page, picked here once for a new subscriber. */
  chosenPlanId?: number | null;
  onChosenPlanRead?: () => void;
}) {
  const [options, setOptions] = useState<SubscribeOptions | null>(null);
  const [channels, setChannels] = useState<PaymentChannel[]>([]);
  const [loadError, setLoadError] = useState(false);

  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null);
  const [channelCode, setChannelCode] = useState<string | null>(null);
  // ADR-130: the FPX bank picked on our page; null for "Other bank" or another channel.
  const [bankCode, setBankCode] = useState<string | null>(null);
  const [starting, setStarting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Founder-requested guided note, 2026-09-24: renew/upgrade have
  // non-obvious expiry/quota mechanics (see MembershipTransitionModal's
  // own doc comment) — gate the pick behind an explanation the customer
  // must acknowledge. `pendingPlan` holds the plan awaiting that
  // acknowledgement; a first-time "Subscribe" (no prior membership) has
  // no transition to explain, so it skips straight to `pickPlan`.
  const [pendingPlan, setPendingPlan] = useState<SubscribePlan | null>(null);

  // One key per tier selection — reused if the customer retries the
  // same "Continue to Payment" click, mirroring checkout's idempotency.
  const idemKey = useRef<string>("");
  const paymentPanel = useRef<HTMLDivElement>(null);
  // The calculator already chose, so the page stops arguing for the other tier.
  const [planWasChosen, setPlanWasChosen] = useState(false);

  useEffect(() => {
    let cancelled = false;
    Promise.all([getSubscribeOptions(token), listPaymentChannels("membership")])
      .then(([opts, chans]) => {
        if (cancelled) return;
        setOptions(opts);
        setChannels(chans);
        const chosen = opts.plans.find((plan) => plan.id === chosenPlanId && plan.relation === "subscribe");
        if (chosen) {
          idemKey.current = crypto.randomUUID();
          setSelectedPlanId(chosen.id);
          setPlanWasChosen(true);
        }
        if (chosenPlanId !== null) onChosenPlanRead?.();
      })
      .catch(() => {
        if (!cancelled) setLoadError(true);
      });
    return () => {
      cancelled = true;
    };
    // Runs once per token: the chosen plan is cleared as soon as it is read.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [token]);

  useEffect(() => {
    if (planWasChosen) paymentPanel.current?.scrollIntoView({ block: "center" });
  }, [planWasChosen]);

  const heroPlanId = useMemo(() => {
    if (!options || options.plans.length === 0 || planWasChosen) return null;
    return options.plans.reduce((a, b) => (b.discountPercent > a.discountPercent ? b : a)).id;
  }, [options, planWasChosen]);

  const selectedPlan = useMemo(
    () => options?.plans.find((p) => p.id === selectedPlanId) ?? null,
    [options, selectedPlanId],
  );

  function pickPlan(plan: SubscribePlan) {
    idemKey.current = crypto.randomUUID();
    setSelectedPlanId(plan.id);
    setError(null);
  }

  function handlePlanClick(plan: SubscribePlan) {
    if (plan.relation === "renew" || plan.relation === "upgrade") {
      setPendingPlan(plan);
      return;
    }
    pickPlan(plan);
  }

  async function startPayment() {
    if (selectedPlanId === null || channelCode === null) return;
    setStarting(true);
    setError(null);
    try {
      const result = await subscribe(token, selectedPlanId, channelCode, idemKey.current, bankCode);
      if (result.checkoutUrl) {
        // ADR-151 decision 7: the return URL carries no reference, so the
        // server's figures for this attempt ride on the marker.
        markCheckoutHere("membership", "membership", null, {
          ref: result.subscriptionNumber,
          value: toMajor(result.totalCharged),
          currency: result.totalCharged.currency,
          name: selectedPlan?.name ?? "Membership",
        });
        window.location.assign(result.checkoutUrl);
        return;
      }
      setError("Could not start the payment. Please try again.");
    } catch (err) {
      if (err instanceof ApiError && err.code === "checkout_closed") {
        // ADR-110 2026-10-29 addendum: that payment was cancelled for good. A new
        // key makes the next click a fresh attempt (an order does the same).
        idemKey.current = crypto.randomUUID();
        setError("That payment was not completed. Choose how to pay and continue to try again.");
        return;
      }
      setError(err instanceof ApiError ? err.message : "Something went wrong. Please try again.");
    } finally {
      setStarting(false);
    }
  }

  if (loadError) {
    return (
      <section className="rounded-lg border-2 border-ink bg-surface-container p-6 text-sm text-on-surface-variant neo">
        Couldn&apos;t load membership plans right now. Refresh to try again.
      </section>
    );
  }

  if (options === null) {
    return <p className="text-sm text-on-surface-variant">Loading plans…</p>;
  }

  return (
    <section className="flex flex-col gap-6">
      <h2 className="border-b-2 border-ink pb-2 font-display text-headline-md uppercase tracking-tight">
        {options.currentPlanId === null ? "Choose a Membership" : "Manage Membership"}
      </h2>

      <div className="grid gap-6 pt-3 md:grid-cols-2">
        {options.plans.map((plan) => {
          const isHero = plan.id === heroPlanId;
          const isDowngrade = plan.relation === "downgrade";
          const isSelected = plan.id === selectedPlanId;

          return (
            <div
              key={plan.id}
              className={[
                "relative flex flex-col rounded-lg border-2 border-ink neo",
                isHero
                  ? "order-first bg-secondary-container text-on-secondary-container md:order-none"
                  : "bg-surface-container-lowest",
                isSelected ? "outline outline-[3px] outline-ink outline-offset-4" : "",
              ].join(" ")}
            >
              {isHero && (
                <span className="absolute -top-3.5 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-sm border-2 border-ink bg-warning px-3 py-1 font-display text-[11px] font-bold uppercase tracking-[0.15em] text-on-warning neo-sm">
                  Best value
                </span>
              )}

              <div className="flex flex-1 flex-col gap-4 p-6">
                <div className="flex items-baseline justify-between gap-3">
                  <span className="font-display text-headline-sm font-bold">{plan.name}</span>
                  {plan.realSavingsPercent != null && (
                    <span
                      className={
                        isHero
                          ? "shrink-0 rounded-sm border-2 border-ink bg-surface-container-lowest px-2.5 py-1 font-display text-[13px] font-bold uppercase tracking-wide text-on-surface"
                          : "shrink-0 rounded-sm border border-ink bg-success px-2 py-0.5 font-display text-[10px] font-bold uppercase tracking-wide text-on-success"
                      }
                    >
                      {/* Bug fix, 2026-09-20: this used to show plan.discountPercent
                        * directly (a "% cut off markup" config value, e.g. "Save 60%")
                        * against a catalog that only ever gave ~5% real savings — the
                        * exact mismatch that started this addendum. realSavingsPercent
                        * is server-computed against a real package, so it always
                        * matches what a member actually pays. */}
                      Save {plan.realSavingsPercent}%
                    </span>
                  )}
                </div>

                <div>
                  <p className="font-mono text-price font-bold">
                    {plan.fee.display}
                    <span
                      className={`font-display text-sm font-bold ${isHero ? "text-on-secondary-container/70" : "text-on-surface-variant"}`}
                    >
                      {" "}
                      /month
                    </span>
                  </p>
                  <p className={`mt-1 text-sm ${isHero ? "text-on-secondary-container/80" : "text-on-surface-variant"}`}>
                    Up to {formatIn(plan.quota.currency, plan.quota.minor, { compact: true })} of member-priced top-ups each cycle.
                  </p>
                </div>

                <div className="mt-auto pt-1">
                  {isDowngrade ? (
                    <>
                      <Button variant="outline" size="sm" disabled onClick={() => {}} className="w-full opacity-60">
                        Downgrade
                      </Button>
                      <p className="mt-1.5 text-xs text-outline">Takes effect when your current membership ends.</p>
                    </>
                  ) : (
                    <Button
                      variant={isSelected ? "outline" : isHero ? "primary" : "outline"}
                      size="sm"
                      onClick={() => handlePlanClick(plan)}
                      className="w-full"
                    >
                      {isSelected ? (
                        <>
                          <Check size={16} weight="bold" /> Selected
                        </>
                      ) : (
                        CTA_LABEL[plan.relation]
                      )}
                    </Button>
                  )}
                </div>
              </div>
            </div>
          );
        })}
      </div>

      {selectedPlan && (
        <div ref={paymentPanel} className="flex flex-col gap-4 rounded-lg border-2 border-ink bg-surface-container-lowest p-6 neo">
          <p className="font-display text-sm font-bold">
            Subscribing to {selectedPlan.name}: {selectedPlan.fee.display}/month
          </p>

          <p className="font-display text-[11px] font-bold uppercase tracking-widest text-outline">Payment Method</p>

          {channels.length === 0 ? (
            <p className="text-sm text-on-surface-variant">No payment methods are available right now.</p>
          ) : (
            <PaymentChannelPicker
              channels={channels}
              selected={channelCode}
              bankCode={bankCode}
              onSelect={(code, bank) => {
                setChannelCode(code);
                setBankCode(bank ?? null);
              }}
            />
          )}

          <p className="text-xs text-outline">
            {selectedPlan.fee.display}/month, plus the payment provider&apos;s fee shown at checkout.
          </p>

          {!paymentsEnabled && <PaymentsUnavailableNotice />}

          <Button
            onClick={startPayment}
            disabled={!paymentsEnabled || starting || channelCode === null || channels.length === 0}
            className="w-full justify-center"
          >
            {starting ? "Starting…" : "Continue to Payment"} <ArrowRight size={16} weight="bold" />
          </Button>

          {error && (
            <p className="rounded-md border-2 border-ink bg-surface-container p-4 text-sm text-on-surface-variant">{error}</p>
          )}
        </div>
      )}

      {pendingPlan && (pendingPlan.relation === "renew" || pendingPlan.relation === "upgrade") && (
        <MembershipTransitionModal
          relation={pendingPlan.relation}
          onClose={() => setPendingPlan(null)}
          onConfirm={() => {
            pickPlan(pendingPlan);
            setPendingPlan(null);
          }}
        />
      )}
    </section>
  );
}
