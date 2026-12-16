"use client";

import { claimPurchaseHere, track } from "@/lib/tracking/track";
import { useEffect, useRef, useState } from "react";
import { useSearchParams } from "next/navigation";
import { useRegionHref, useRegionRouter } from "@/components/RegionLink";
import { Envelope, ShieldCheck, SignOut, SpinnerGap, WarningCircle } from "@phosphor-icons/react/dist/ssr";
import { ApiError } from "@/lib/api-client";
import { sendOtp, verifyOtp, getMe, getCheckoutStatus, type MembershipMe, type MembershipOffer } from "@/lib/membership";
import { setMembershipToken, clearMembershipToken } from "@/lib/membership-session";
import { clearPendingSignIn, savePendingSignIn, usePendingSignIn } from "@/lib/membership-signin";
import { useMembershipToken } from "@/hooks/useMembershipToken";
import Button from "@/components/ui/Button";
import StatusBadge from "@/components/order/StatusBadge";
import OtpInput from "@/components/order/OtpInput";
import MembershipLanding from "@/components/order/MembershipLanding";
import MembershipSubscribe from "@/components/order/MembershipSubscribe";
import MembershipWhatsAppReminder from "@/components/order/MembershipWhatsAppReminder";

const POST_PAYMENT_POLL_MS = 3_000;
const POST_PAYMENT_POLL_MAX = 10; // ~30s before we tell them to check their email

/**
 * ADR-027's 2026-08-29 addendum, decisions 24/25: one entry point for
 * both a new subscriber and an existing member checking status — same
 * verify gate either way. A stored, still-valid token (decision 23,
 * 30-day rolling window) skips straight to the dashboard, no OTP
 * needed. The "subscribe" side of decision 4's two-tier flow isn't
 * built yet (checkout wiring, ADR-027's own later phase) — a verified
 * visitor with no active membership sees an honest "coming soon" state
 * here, not a fake subscribe form.
 *
 * The visible step is deliberately *derived* from `token`/`dashboard`,
 * not stored as its own state machine — avoids the react-hooks/
 * set-state-in-effect trap (a synchronous setState in an effect body,
 * this codebase's own documented gotcha, AGENTS.md) that a naive
 * "check localStorage on mount, setStep()" effect would hit.
 * useMembershipToken() (useSyncExternalStore, same shape as admin's
 * useClientSession()) is what makes `token` SSR-safe in the first place.
 */
export default function MembershipClient({ paymentsEnabled = true, offer }: { paymentsEnabled?: boolean; offer: MembershipOffer | null }) {
  const token = useMembershipToken();
  const router = useRegionRouter();
  const inRegion = useRegionHref();
  const searchParams = useSearchParams();
  // "return" since ADR-022's multi-gateway review (decision 8); "success" / "failed" stay for links made before it.
  const checkoutParam = searchParams.get("checkout");

  const pending = usePendingSignIn();
  const [email, setEmail] = useState("");
  const [code, setCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [sending, setSending] = useState(false);
  const [verifying, setVerifying] = useState(false);
  const [dashboard, setDashboard] = useState<MembershipMe | null>(null);
  const [confirmTimedOut, setConfirmTimedOut] = useState(false);
  // The server's answer for a "return" landing: undefined until it arrives.
  const [returnStatus, setReturnStatus] = useState<string | null | undefined>(undefined);

  // ADR-022 multi-gateway review addendum, decision 8: the gateway sends the
  // member back to /membership?checkout=return whatever happened, and the
  // server (which asks the gateway once) says whether the payment went
  // through. Then poll /me until the membership lands (or ~30s passes, at
  // which point the receipt email is the fallback). Every setState is
  // inside a callback, never synchronous in the effect body.
  const returned = checkoutParam === "return";
  useEffect(() => {
    if (!returned || token === null) return;
    getCheckoutStatus(token)
      .then(setReturnStatus)
      .catch(() => setReturnStatus(null));
  }, [returned, token]);
  const paymentFailed = checkoutParam === "failed" || returnStatus === "failed" || returnStatus === "expired";
  const paymentGoingThrough = checkoutParam === "success" || (returned && returnStatus !== undefined && !paymentFailed);
  const awaitingActivation = paymentGoingThrough && token !== null && (dashboard?.membership ?? null) === null;

  // ADR-151 decision 7: once the paid membership shows, the browser that
  // started the payment sends `purchase` (its marker carries the server's
  // subscription number and charged total), once.
  const membershipActive = (dashboard?.membership ?? null) !== null;
  useEffect(() => {
    if (!(checkoutParam === "success" || returnStatus === "paid") || !membershipActive) return;
    const marker = claimPurchaseHere("membership");
    if (!marker?.detail) return;
    track({
      name: "purchase",
      item: { gameSlug: "membership", gameName: "Membership", packageName: marker.detail.name, kind: "membership" },
      valueRm: marker.detail.valueRm,
      currency: marker.detail.currency,
      coupon: null,
      orderNumber: marker.detail.ref,
    });
  }, [checkoutParam, returnStatus, membershipActive]);
  useEffect(() => {
    if (!awaitingActivation) return;

    let tries = 0;
    const id = setInterval(() => {
      tries += 1;
      getMe(token!)
        .then((me) => {
          if (me.membership !== null) {
            setDashboard(me);
            router.replace("/membership");
          } else if (tries >= POST_PAYMENT_POLL_MAX) {
            clearInterval(id);
            setConfirmTimedOut(true);
          }
        })
        .catch(() => {
          /* transient — keep polling until the try cap */
        });
    }, POST_PAYMENT_POLL_MS);

    return () => clearInterval(id);
  }, [awaitingActivation, token, router]);

  // Fetches the dashboard whenever a valid token appears (fresh verify,
  // or one already sitting in localStorage from a prior visit) — every
  // setState here happens inside the promise chain, never synchronously
  // in the effect body itself, matching TrackOrderClient's own
  // established pattern for this exact lint rule.
  useEffect(() => {
    if (token === null) return;
    getMe(token)
      .then(setDashboard)
      .catch(() => clearMembershipToken());
  }, [token]);

  // Moving between the landing page and a sign-in step replaces the whole
  // view, often from far down the page.
  const signInStep = pending?.step ?? null;
  const shownStep = useRef(signInStep);
  useEffect(() => {
    if (shownStep.current === signInStep) return;
    shownStep.current = signInStep;
    window.scrollTo(0, 0);
  }, [signInStep]);

  async function handleSendCode(e: React.FormEvent) {
    e.preventDefault();
    if (!email.trim()) return;
    setSending(true);
    setError(null);
    try {
      await sendOtp(email.trim());
      savePendingSignIn({ step: "otp", email: email.trim(), planId: pending?.planId ?? null });
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not send a code. Try again in a moment.");
    } finally {
      setSending(false);
    }
  }

  async function handleVerify(e: React.FormEvent) {
    e.preventDefault();
    if (code.length !== 6) return;
    setVerifying(true);
    setError(null);
    try {
      const newToken = await verifyOtp(pending?.email ?? "", code);
      setMembershipToken(newToken); // triggers the effect above via useMembershipToken()'s subscription
      // A chosen plan stays until MembershipSubscribe has read it.
      if (pending?.planId == null) clearPendingSignIn();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "That code didn't work. Check it and try again.");
    } finally {
      setVerifying(false);
    }
  }

  function handleSignOut() {
    clearMembershipToken();
    setDashboard(null);
    clearPendingSignIn();
    setEmail("");
    setCode("");
  }

  if (token !== null && dashboard === null) {
    return <p className="mx-auto max-w-[560px] px-4 py-10 text-sm text-on-surface-variant">Loading…</p>;
  }

  if (token === null && pending === null && offer !== null) {
    return (
      <MembershipLanding
        offer={offer}
        onSignIn={(planId) => savePendingSignIn({ step: "email", email: "", planId })}
      />
    );
  }

  if (token === null && pending?.step !== "otp") {
    const chosenPlan = offer?.plans.find((plan) => plan.id === pending?.planId) ?? null;

    return (
      <div className="mx-auto max-w-[420px] px-4 py-10 lg:py-16">
        <h1 className="font-display mb-2 text-3xl font-bold uppercase lg:text-headline-lg tracking-tight">
          {chosenPlan ? `Subscribe to ${chosenPlan.name}` : "Membership"}
        </h1>
        <p className="mb-6 text-sm text-on-surface-variant">
          {chosenPlan && `${chosenPlan.fee.display} for 30 days. `}
          Enter your email, and we&apos;ll send a code to verify it&apos;s you.
        </p>
        <form onSubmit={handleSendCode} className="flex flex-col gap-3">
          <div className="flex min-h-11 items-center gap-2 rounded-md border-2 border-ink bg-surface-container-lowest px-3.5">
            <Envelope size={16} className="shrink-0 text-on-surface-variant" />
            <input
              type="email"
              autoComplete="email"
              aria-label="Email address"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="you@example.com"
              className="w-full bg-transparent text-sm  text-on-surface placeholder:text-on-surface-variant focus:outline-none"
            />
          </div>
          <Button type="submit" disabled={sending || !email.trim()} className="justify-center">
            {sending ? "Sending…" : "Send Code"}
          </Button>
        </form>
        {error && <p className="mt-4 rounded-md border-2 border-ink bg-surface-container p-4 text-sm text-on-surface-variant">{error}</p>}
        {offer !== null && (
          <button
            type="button"
            onClick={() => {
              clearPendingSignIn();
              setError(null);
            }}
            className="mt-4 block min-h-11 w-full text-center text-sm text-on-surface-variant hover:text-on-surface"
          >
            Back to membership
          </button>
        )}
      </div>
    );
  }

  if (token === null) {
    return (
      <div className="mx-auto max-w-[420px] px-4 py-10 lg:py-16">
        <h1 className="font-display mb-2 text-3xl font-bold uppercase lg:text-headline-lg tracking-tight">Enter Your Code</h1>
        <p className="mb-2 text-sm text-on-surface-variant">We sent a 6-digit code to {pending?.email}. It expires in 10 minutes.</p>
        <p className="mb-6 text-sm text-on-surface-variant">Can&apos;t find it? Check your Spam or Junk folder, and mark the email as Not spam.</p>
        <form onSubmit={handleVerify} className="flex flex-col items-center gap-4">
          <OtpInput value={code} onChange={setCode} disabled={verifying} />
          <Button type="submit" disabled={verifying || code.length !== 6} className="w-full justify-center">
            {verifying ? "Verifying…" : "Verify"}
          </Button>
        </form>
        {error && <p className="mt-4 rounded-md border-2 border-ink bg-surface-container p-4 text-sm text-on-surface-variant">{error}</p>}
        <button
          type="button"
          onClick={() => {
            savePendingSignIn({ step: "email", email: "", planId: pending?.planId ?? null });
            setCode("");
            setError(null);
          }}
          className="mt-4 block w-full text-center text-sm text-on-surface-variant hover:text-on-surface"
        >
          Use a different email
        </button>
      </div>
    );
  }

  // Unreachable — the `dashboard === null` loading path returned above;
  // this narrows it for the rest of the render.
  if (dashboard === null) return null;

  const orders = dashboard.orderHistory;

  return (
    <div className="mx-auto flex max-w-[1000px] flex-col gap-8 px-4 py-10 lg:py-16">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <h1 className="font-display text-3xl font-bold uppercase lg:text-headline-lg tracking-tight">Membership &amp; Account</h1>
        <Button variant="outline" size="sm" onClick={handleSignOut}>
          <SignOut size={16} weight="bold" /> Sign Out
        </Button>
      </div>

      {paymentFailed && (
        <section className="flex items-center gap-3 rounded-lg border-2 border-ink bg-warning p-4 text-sm text-on-warning neo">
          <WarningCircle size={20} weight="fill" className="shrink-0" />
          Payment wasn&apos;t completed. Nothing was charged, pick a plan below to try again.
        </section>
      )}

      {/* Membership status — the active card, or a plain "not a member yet"
          orientation line above the tier cards (ADR-068 PR-2 review). */}
      {!dashboard.membership && (
        <section className="rounded-lg border-2 border-ink bg-surface-container p-5 neo-sm">
          <p className="font-display text-headline-sm font-bold">You&apos;re not a member yet</p>
          <p className="mt-1 text-sm text-on-surface-variant">
            Verified as <span className="font-medium text-on-surface">{dashboard.email}</span>. Choose a plan below to
            unlock member pricing on every top-up.
          </p>
        </section>
      )}
      {dashboard.membership && (
        <section className="flex flex-col items-start justify-between gap-6 rounded-lg border-2 border-ink bg-surface-container-lowest p-6 neo md:flex-row md:items-center md:p-8">
          <div>
            <div className="mb-2 flex items-center gap-3">
              <ShieldCheck size={26} weight="fill" className="text-success" />
              <span className="font-display text-headline-md">{dashboard.membership.tierName}</span>
              <span className="rounded-sm border border-ink bg-success px-2 py-0.5 font-display text-[10px] font-bold uppercase tracking-wide text-on-success">
                {dashboard.membership.status}
              </span>
            </div>
            <p className="text-sm text-on-surface-variant">Your current membership level.</p>
          </div>
          <div className="w-full border-t-2 border-ink pt-4 md:w-auto md:border-l-2 md:border-t-0 md:pl-6 md:pt-0 md:text-right">
            <p className="font-display text-[11px] font-bold uppercase tracking-widest text-outline">Quota Remaining</p>
            <p className="font-mono text-price font-bold">{dashboard.membership.quotaRemaining.display}</p>
            <p className="mt-2 font-display text-[11px] font-bold uppercase tracking-widest text-outline">Renews / Expires</p>
            <p className="text-sm font-semibold">{new Date(dashboard.membership.expiresAt).toLocaleDateString()}</p>
          </div>
        </section>
      )}
      {dashboard.membership && <MembershipWhatsAppReminder state={dashboard.membership.whatsappReminder} />}

      {/* Post-payment activation (ADR-068 decision 12) */}
      {awaitingActivation && !confirmTimedOut && (
        <section className="flex items-center gap-3 rounded-lg border-2 border-ink bg-surface-container-lowest p-6 text-sm neo">
          <SpinnerGap size={20} weight="bold" className="shrink-0 animate-spin" />
          Confirming your payment… this usually takes a few seconds.
        </section>
      )}
      {awaitingActivation && confirmTimedOut && (
        <section className="flex flex-col gap-3 rounded-lg border-2 border-ink bg-surface-container p-6 text-sm neo">
          <span className="flex items-center gap-3">
            <WarningCircle size={20} weight="fill" className="shrink-0" />
            This is taking longer than usual. If you completed payment, your membership will activate shortly and a receipt is on its way to your email.
          </span>
          <Button
            variant="outline"
            size="sm"
            onClick={() => window.location.assign(inRegion("/membership"))}
            className="self-start"
          >
            Check again
          </Button>
        </section>
      )}

      {/* Subscribe / renew / upgrade (ADR-068 decision 13) */}
      {!awaitingActivation && (
        <MembershipSubscribe
          token={token}
          paymentsEnabled={paymentsEnabled}
          chosenPlanId={pending?.planId ?? null}
          onChosenPlanRead={clearPendingSignIn}
        />
      )}

      {/* Order history */}
      <section className="flex flex-col gap-4">
        <h2 className="border-b-2 border-ink pb-2 font-display text-headline-md uppercase tracking-tight">Order History</h2>
        {orders.length ? (
          <div className="overflow-x-auto rounded-lg border-2 border-ink bg-surface-container-lowest neo">
            <table className="w-full border-collapse text-left text-sm">
              <thead>
                <tr className="border-b-2 border-ink bg-surface-container-high">
                  <th className="whitespace-nowrap p-4 font-display text-[11px] font-bold uppercase tracking-wide">Date</th>
                  <th className="p-4 font-display text-[11px] font-bold uppercase tracking-wide">Game / Package</th>
                  <th className="whitespace-nowrap p-4 font-display text-[11px] font-bold uppercase tracking-wide">Order #</th>
                  <th className="p-4 text-right font-display text-[11px] font-bold uppercase tracking-wide">Price</th>
                  <th className="p-4 text-center font-display text-[11px] font-bold uppercase tracking-wide">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/15">
                {orders.map((order) => (
                  <tr key={order.orderNumber} className="hover:bg-surface-container-low">
                    <td className="whitespace-nowrap p-4 font-mono text-[13px] text-on-surface-variant">
                      {order.createdAt ? new Date(order.createdAt).toLocaleDateString() : "-"}
                    </td>
                    <td className="p-4 font-medium">
                      {order.gameName ?? "-"}
                      {order.packageName ? <span className="text-on-surface-variant"> · {order.packageName}</span> : null}
                    </td>
                    <td className="whitespace-nowrap p-4 font-mono text-[12px] text-on-surface-variant">{order.orderNumber}</td>
                    <td className="p-4 text-right font-mono font-bold">{order.finalAmount.display}</td>
                    <td className="p-4 text-center">
                      <StatusBadge
                        type={order.paymentStatus === "paid" ? "delivery" : "payment"}
                        status={order.paymentStatus === "paid" ? order.deliveryStatus : order.paymentStatus}
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <p className="rounded-lg border-2 border-ink bg-surface-container p-6 text-sm text-on-surface-variant">
            No orders found under this email yet.
          </p>
        )}
      </section>
    </div>
  );
}
