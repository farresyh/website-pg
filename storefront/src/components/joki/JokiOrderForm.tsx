"use client";

import { markCheckoutHere, trackingContext } from "@/lib/tracking/track";
import { useEffect, useRef, useState } from "react";
import { useRegionRouter } from "@/components/RegionLink";
import { ApiError } from "@/lib/api-client";
import {
  CheckoutContactSchema,
  extractCheckoutRedirectUrl,
  previewCheckoutTotal,
  submitCheckout,
  type CheckoutTotalPreview,
} from "@/lib/checkout";
import type { Game, GamePackage } from "@/lib/catalog";
import type { JokiCatalog, JokiSelection } from "@/lib/joki";
import { useJokiClimb } from "@/hooks/useJokiClimb";
import type { PaymentChannel } from "@/lib/payment-methods";
import { belowMinimumNote, methodFits, type MethodFits } from "@/lib/payment-groups";
import Stepper, { type StepInfo } from "@/components/order/Stepper";
import StepCard from "@/components/order/StepCard";
import LoginAccountFields, { loginFormReady, loginIdentifier } from "@/components/order/LoginAccountFields";
import PaymentChannelPicker from "@/components/order/PaymentChannelPicker";
import OrderSummarySidebar from "@/components/order/OrderSummarySidebar";
import PaymentsUnavailableNotice from "@/components/order/PaymentsUnavailableNotice";
import ReviewModal from "@/components/order/ReviewModal";
import MobileCheckoutBar from "@/components/order/MobileCheckoutBar";
import RedirectingOverlay from "@/components/order/RedirectingOverlay";
import { idInputClass, idLabelClass } from "@/components/order/idFields";
import JokiClimbStep from "@/components/joki/JokiClimbStep";
import { readGuestContact } from "@/lib/guest-contact";
import { emptyPhone, phoneFields, type Phone } from "@/lib/phone";
import { formatMoney, toMinor, myr } from "@/lib/money";

/**
 * ADR-126 decisions 3-8, 12, 13: the `/joki` order, the same gated
 * three-step shape as the top-up order page (OrderForm) and the same
 * checkout: Choose your climb → Account & requests → Payment, then the
 * shared Review Modal. The climb is priced only by the backend
 * (`/api/joki/quote`, then `/api/checkout/preview-totals` with the fee),
 * the same JokiPricingService checkout charges with — never here (ORD-9).
 */
export default function JokiOrderForm({ catalog, paymentChannels, paymentsEnabled = true }: {
  catalog: JokiCatalog;
  paymentChannels: PaymentChannel[];
  /** ADR-131 decision 20: false on a branded domain not yet approved for payments. */
  paymentsEnabled?: boolean;
}) {
  const router = useRegionRouter();
  const { settings, credentialFields } = catalog;

  // The joki game as the shared order components read it.
  const game: Game = {
    id: catalog.game.id,
    slug: catalog.game.slug,
    name: catalog.game.name,
    category: "Joki",
    imageUrl: catalog.game.image_url,
    priceFrom: null,
    extraField: null,
    playerValidatorEnabled: false,
    addedAt: "",
    noIndex: false,
    contentSummary: null,
    contentPublishedAt: null,
  };

  // Step 1: the climb.
  const climb = useJokiClimb(catalog);
  const { purchase, climbInput } = climb;

  // Step 2: the login and the customer's requests. React state only, never storage (ADR-124 decision 8).
  const [credentials, setCredentials] = useState<Record<string, string>>({});
  const [credentialConsent, setCredentialConsent] = useState(false);
  const [role, setRole] = useState("");
  const [heroRequest, setHeroRequest] = useState("");
  const [playWindow, setPlayWindow] = useState("");

  // The joki block every backend call takes; the price is never in it.
  const selection: JokiSelection = {
    ...climbInput,
    role: role || undefined,
    hero_request: heroRequest.trim() || undefined,
    play_window: playWindow.trim() || undefined,
  };

  // Step 3 and the review.
  const [channelCode, setChannelCode] = useState<string | null>(null);
  const [bankCode, setBankCode] = useState<string | null>(null);
  const selectedChannel = paymentChannels.find((c) => c.channelCode === channelCode) ?? null;
  const [customerEmail, setCustomerEmail] = useState("");
  const [customerName, setCustomerName] = useState("");
  const [customerPhone, setCustomerPhone] = useState<Phone>(emptyPhone);
  const [reviewOpen, setReviewOpen] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [redirecting, setRedirecting] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [voucherCode, setVoucherCode] = useState<string | null>(null);
  const [checkoutAttempt, setCheckoutAttempt] = useState(0);
  const idempotencyKeyRef = useRef<string | null>(null);

  const step1Complete = purchase !== null;
  const step2Complete = loginFormReady(credentialFields, credentials, credentialConsent);
  const step3Complete = channelCode !== null;
  const readyForReview = step1Complete && step2Complete && step3Complete;
  // ADR-131: the steps can all be done and the store still cannot take the payment.
  const canPay = readyForReview && paymentsEnabled;

  const steps: StepInfo[] = [
    { label: "Choose Climb", state: step1Complete ? "done" : "active" },
    { label: "Account", state: step2Complete && step1Complete ? "done" : step1Complete ? "active" : "pending" },
    { label: "Payment Method", state: step3Complete && readyForReview ? "done" : step1Complete && step2Complete ? "active" : "pending" },
  ];

  // The fee-inclusive total, from the same endpoint (and pricing) checkout uses. Before a
  // channel is picked it gives the fee base the picker greys methods against
  // (ADR-022 2026-12-11 PayLater addendum, decision 9); the breakdown waits for a channel.
  const contactForVoucher = voucherCode ? [customerEmail, customerPhone] : [null, null];
  const totalKey = purchase
    ? JSON.stringify([purchase.packageId, climbInput, channelCode, voucherCode, ...contactForVoucher, checkoutAttempt])
    : null;
  const [totalState, setTotalState] = useState<{ key: string; result: CheckoutTotalPreview } | null>(null);
  const [failedTotalKey, setFailedTotalKey] = useState<string | null>(null);
  const currentPreview = totalState && totalState.key === totalKey ? totalState.result : null;
  const preview = channelCode ? currentPreview : null;
  const [methodFitState, setMethodFitState] = useState<{ key: string; fits: MethodFits } | null>(null);
  // Kept across a channel change (which method fits doesn't depend on it), reset when the purchase changes.
  const purchaseKey = purchase ? JSON.stringify([purchase.packageId, climbInput]) : null;
  const fits = methodFitState && methodFitState.key === purchaseKey ? methodFitState.fits : null;
  const [channelNote, setChannelNote] = useState<string | null>(null);

  const purchasePackageId = purchase?.packageId ?? null;
  const gameId = catalog.game.id;
  useEffect(() => {
    if (!totalKey || purchasePackageId === null) return;
    let cancelled = false;
    const timer = setTimeout(() => {
      previewCheckoutTotal({
        game_id: gameId,
        package_id: purchasePackageId,
        channel_code: channelCode ?? undefined,
        voucher_code: voucherCode ?? undefined,
        customer_email: voucherCode ? customerEmail : undefined,
        ...(voucherCode ? phoneFields(customerPhone) : {}),
        joki: climbInput ?? undefined,
      })
        .then((result) => {
          if (cancelled) return;
          setTotalState({ key: totalKey, result });
          if (purchaseKey) setMethodFitState({ key: purchaseKey, fits: methodFits(result.methods) });
          // Decision 7: the total after discounts fell under the picked method's minimum.
          const picked = paymentChannels.find((c) => c.channelCode === channelCode);
          if (picked && !result.channel_allowed) {
            setChannelCode(null);
            setChannelNote(belowMinimumNote(picked));
          }
        })
        .catch(() => {
          // No breakdown shown; checkout still prices server-side (ORD-9).
          if (!cancelled) setFailedTotalKey(totalKey);
        });
    }, 150);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [totalKey, purchaseKey, purchasePackageId, gameId, channelCode, voucherCode, customerEmail, customerPhone, climbInput, paymentChannels]);

  // React Compiler memoizes these; no manual useCallback.
  function changeVoucher(code: string | null) {
    idempotencyKeyRef.current = crypto.randomUUID();
    setVoucherCode(code);
  }

  function openReview() {
    idempotencyKeyRef.current = crypto.randomUUID();
    setVoucherCode(null);
    const saved = readGuestContact();
    setCustomerEmail((prev) => prev || (saved.email ?? ""));
    setCustomerName((prev) => prev || (saved.name ?? ""));
    setCustomerPhone((prev) => (prev.number ? prev : (saved.phone ?? prev)));
    setReviewOpen(true);
  }
  function closeReview() {
    setReviewOpen(false);
  }

  async function handleConfirmPayment() {
    if (!purchase || !channelCode) return;
    const contact = CheckoutContactSchema.safeParse({ customer_email: customerEmail, customer_name: customerName, ...phoneFields(customerPhone) });
    if (!contact.success) {
      setSubmitError(contact.error.issues[0]?.message ?? "Check your contact details and try again.");
      return;
    }

    setSubmitting(true);
    setSubmitError(null);
    try {
      const result = await submitCheckout({
        game_id: game.id,
        package_id: purchase.packageId,
        ...contact.data,
        credentials,
        credential_consent: credentialConsent,
        joki: selection,
        channel_code: channelCode,
        fpx_bank_code: bankCode ?? undefined,
        idempotency_key: idempotencyKeyRef.current ?? crypto.randomUUID(),
        voucher_code: voucherCode ?? undefined,
        // Overwritten server-side with the real order's status page (see OrderForm).
        // ADR-151 decision 12: attribution context (owned brands keep it 30 days).
        tracking: trackingContext(),
        channel_properties: {
          success_return_url: `${window.location.origin}/track-order`,
          failure_return_url: `${window.location.origin}/track-order`,
        },
      });
      const redirectUrl = extractCheckoutRedirectUrl(result.payment_actions);
      setRedirecting(true);
      // ADR-151 decision 6: joki sends `purchase` only, from the status page
      // this marker unlocks.
      markCheckoutHere(result.order_number, "joki", null);
      if (redirectUrl) window.location.assign(redirectUrl);
      else router.push(`/order/status/${encodeURIComponent(result.order_number)}`);
    } catch (err) {
      if (err instanceof ApiError && err.code === "checkout_closed") {
        idempotencyKeyRef.current = crypto.randomUUID();
        setVoucherCode(null);
        setCheckoutAttempt((n) => n + 1);
      }
      setSubmitError(err instanceof ApiError ? err.message : "Couldn't reach checkout. Please try again in a moment.");
    } finally {
      setSubmitting(false);
    }
  }

  const summaryPackage: GamePackage | null = purchase ? { id: purchase.packageId, name: purchase.name, price: myr(toMinor(purchase.priceRm)) } : null;
  const accountLabel = credentialFields.find((f) => f.isIdentifier)?.label ?? "Login";
  const accountValue = loginIdentifier(credentialFields, credentials);

  return (
    <div className="grid gap-5 lg:grid-cols-[1fr_360px] lg:items-start">
      <div className="flex flex-col gap-5">
        {!paymentsEnabled && <PaymentsUnavailableNotice />}
        <Stepper steps={steps} />

        <StepCard number={1} title="Choose Your Climb" locked={false}>
          <JokiClimbStep climb={climb} catalog={catalog} />
        </StepCard>

        <StepCard number={2} title="Your Account & Requests" locked={!step1Complete} lockHint="Choose your climb first">
          <LoginAccountFields
            fields={credentialFields}
            values={credentials}
            setValue={(key: string, value: string) => setCredentials((prev) => ({ ...prev, [key]: value }))}
            consentText={catalog.credential_consent_text}
            consent={credentialConsent}
            setConsent={setCredentialConsent}
          />
          <div className="mt-5 grid gap-4 border-t-2 border-ink/10 pt-5 sm:grid-cols-2">
            <div>
              <label htmlFor="joki-role" className={idLabelClass}>Role <span className="font-normal text-on-surface-variant">(optional)</span></label>
              <select id="joki-role" className={`${idInputClass} w-full`} value={role} onChange={(e) => setRole(e.target.value)}>
                <option value="">Any role</option>
                {settings.roles.map((r) => (
                  <option key={r} value={r}>{r}</option>
                ))}
              </select>
            </div>
            <div>
              <label htmlFor="joki-hero" className={idLabelClass}>Hero requests <span className="font-normal text-on-surface-variant">(optional)</span></label>
              <input id="joki-hero" maxLength={255} placeholder="e.g. Ling, Fanny" className={`${idInputClass} w-full`} value={heroRequest} onChange={(e) => setHeroRequest(e.target.value)} />
            </div>
            <div className="sm:col-span-2">
              <label htmlFor="joki-window" className={idLabelClass}>When can we play? <span className="font-normal text-on-surface-variant">(optional)</span></label>
              <input id="joki-window" maxLength={255} placeholder="e.g. weekdays 9am – 6pm, so you're not logged in" className={`${idInputClass} w-full`} value={playWindow} onChange={(e) => setPlayWindow(e.target.value)} />
            </div>
          </div>
        </StepCard>

        <StepCard number={3} title="Choose Payment Method" locked={!(step1Complete && step2Complete)} lockHint="Fill in your account first">
          <PaymentChannelPicker
            channels={paymentChannels}
            selected={channelCode}
            bankCode={bankCode}
            fits={fits}
            onSelect={(code, bank) => {
              setChannelCode(code);
              setBankCode(bank ?? null);
              setChannelNote(null);
            }}
          />
          {channelNote && (
            <p role="status" className="mt-3 text-xs font-medium text-on-surface-variant">
              {channelNote}
            </p>
          )}
        </StepCard>
      </div>

      <div className="flex flex-col gap-5 lg:sticky lg:top-20">
        <div className="hidden lg:block">
          <OrderSummarySidebar
            game={game}
            selectedPackage={summaryPackage}
            preview={preview}
            playerId={accountValue}
            playerLabel={accountLabel}
            serverId=""
            ready={canPay}
            onReview={openReview}
          />
        </div>
      </div>

      <MobileCheckoutBar
        total={preview ? preview.final_amount_money.display : formatMoney(toMinor(purchase?.priceRm ?? 0), "MYR")}
        ready={readyForReview}
        paymentsEnabled={paymentsEnabled}
        onReview={openReview}
      />

      {/* Mounted only while open, as in OrderForm: openReview() clears the voucher. */}
      {summaryPackage && selectedChannel && reviewOpen && (
        <ReviewModal
          key={checkoutAttempt}
          open={reviewOpen}
          onClose={closeReview}
          game={game}
          pkg={summaryPackage}
          preview={preview}
          previewFailed={failedTotalKey !== null && failedTotalKey === totalKey}
          playerId={accountValue}
          playerLabel={accountLabel}
          loginGame
          serverId=""
          channelLabel={selectedChannel.label}
          customerEmail={customerEmail}
          setCustomerEmail={setCustomerEmail}
          customerName={customerName}
          setCustomerName={setCustomerName}
          customerPhone={customerPhone}
          setCustomerPhone={setCustomerPhone}
          submitting={submitting}
          submitError={submitError}
          onConfirm={handleConfirmPayment}
          onVoucherChange={changeVoucher}
          joki={selection}
        />
      )}

      {redirecting && <RedirectingOverlay />}
    </div>
  );
}
