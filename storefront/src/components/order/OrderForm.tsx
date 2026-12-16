"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { useSearchParams } from "next/navigation";
import { useRegion, useRegionRouter } from "@/components/RegionLink";
import { ApiError } from "@/lib/api-client";
import {
  validatePlayer,
  submitCheckout,
  extractCheckoutRedirectUrl,
  previewCheckoutTotal,
  CheckoutContactSchema,
  type ValidatePlayerResult,
  type CheckoutTotalPreview,
} from "@/lib/checkout";
import { getGamePackages, isLoginGame, type GameDetail, type GamePackage } from "@/lib/catalog";
import { loginIdentifier } from "@/components/order/LoginAccountFields";
import { getMembershipToken } from "@/lib/membership-session";
import { useMembershipToken } from "@/hooks/useMembershipToken";
import { getMe, memberQuotaView, type MembershipPlan } from "@/lib/membership";
import type { PaymentChannel } from "@/lib/payment-methods";
import { belowMinimumNote, methodFits, type MethodFits } from "@/lib/payment-groups";
import Button from "@/components/ui/Button";
import Stepper, { type StepInfo } from "@/components/order/Stepper";
import StepCard from "@/components/order/StepCard";
import Step1AccountInfo from "@/components/order/Step1AccountInfo";
import PackageGrid from "@/components/order/PackageGrid";
import OrderSummarySidebar from "@/components/order/OrderSummarySidebar";
import MembershipPromoCard from "@/components/order/MembershipPromoCard";
import ReviewModal from "@/components/order/ReviewModal";
import PaymentChannelPicker from "@/components/order/PaymentChannelPicker";
import PaymentsUnavailableNotice from "@/components/order/PaymentsUnavailableNotice";
import { dismissPromoNote, forgetPromoCode } from "@/lib/promo";
import { beforeLeaving, markCheckoutHere, track, trackingContext } from "@/lib/tracking/track";
import { useOncePerVisit } from "@/lib/tracking/useOncePerVisit";
import type { TrackItem } from "@/lib/tracking/adapters";
import { emptyPhone, phoneFields, savedPhone, type Phone } from "@/lib/phone";
import { REGIONS } from "@/lib/region";
import { formatMoney, toMajor, type Money } from "@/lib/money";

interface OrderFormProps {
  /** ADR-097 decision 9 — needs GameDetail (not the narrower Game), for zoneOptions. */
  game: GameDetail;
  /** SSR-fetched, anonymous "best tier" anchor pricing. */
  packages: GamePackage[];
  paymentChannels: PaymentChannel[];
  /** ADR-055 decision 3: both tiers (`name`/`fee_sen`/`discount_percent`), `[]` when the membership kill switch is off. */
  membershipPlans: MembershipPlan[];
  /**
   * ADR-071 PR2b (ADR-027 addendum) — when the membership session cookie
   * was present at SSR (`ssrMembershipToken`), `MemberAwareOrderForm`
   * resolved these server-side (personalized packages + member info), so
   * a member who verified before shopping pays no client round trip.
   * `null` for a guest.
   */
  memberPackages?: GamePackage[] | null;
  memberSession?: { tierName: string | null; email: string | null; quotaRemaining: Money | null; membershipElsewhere: string | null; quotaResetsAt: string | null } | null;
  ssrMembershipToken?: string | null;
  /** ADR-131 decision 20: false on a branded domain not yet approved for payments. */
  paymentsEnabled?: boolean;
}

/**
 * Gated 3-step wizard (PRD §7.1): Enter ID → Choose Package → Payment
 * Method — each step locked until the one before it is done, mirrors
 * the reference design's own "decision made before building." Editing
 * the Player ID after Step 1 is done re-locks Step 2/3 (a stale
 * validation shouldn't silently carry over to a new ID). Once all 3
 * are done, the sidebar's "Review & Pay" opens the Review Modal — the
 * real last checkpoint (T&C + contact details) before submitCheckout()
 * ever fires.
 */
export default function OrderForm({
  game,
  packages: initialPackages,
  paymentChannels,
  membershipPlans,
  memberPackages = null,
  memberSession: ssrMemberSession = null,
  ssrMembershipToken = null,
  paymentsEnabled = true,
}: OrderFormProps) {
  const router = useRegionRouter();
  const region = useRegion();
  const membershipToken = useMembershipToken();

  // ADR-055 (bug fix, 2026-08-30) + ADR-071 PR2b: the `packages` prop is
  // the anonymous "best tier" anchor; a member sees their own tier's
  // price. Seeded from what `MemberAwareOrderForm` already resolved for
  // the SSR cookie token (`memberPackages` / `ssrMemberSession`), so a
  // member who verified before shopping pays no client round trip.
  // Keyed by token/slug so a stale value never lingers when either
  // changes.
  const [personalized, setPersonalized] = useState<{ token: string; slug: string; packages: GamePackage[] } | null>(
    ssrMembershipToken && memberPackages
      ? { token: ssrMembershipToken, slug: game.slug, packages: memberPackages }
      : null,
  );
  const packages =
    personalized && personalized.token === membershipToken && personalized.slug === game.slug
      ? personalized.packages
      : initialPackages;

  // ADR-055 decision 2/6: the visitor's own tier (+ ADR-068 decision 16:
  // their verified email, which the checkout contact field is bound to).
  const [memberSession, setMemberSession] = useState<{
    token: string;
    tierName: string | null;
    email: string | null;
    quotaRemaining: Money | null;
    membershipElsewhere: string | null;
    quotaResetsAt: string | null;
  } | null>(
    ssrMembershipToken
      ? {
          token: ssrMembershipToken,
          tierName: ssrMemberSession?.tierName ?? null,
          email: ssrMemberSession?.email ?? null,
          quotaRemaining: ssrMemberSession?.quotaRemaining ?? null,
          membershipElsewhere: ssrMemberSession?.membershipElsewhere ?? null,
          quotaResetsAt: ssrMemberSession?.quotaResetsAt ?? null,
        }
      : null,
  );
  const activeSession = memberSession && memberSession.token === membershipToken ? memberSession : null;
  const activeTierName = activeSession?.tierName ?? null;
  const memberEmail = activeSession?.email ?? null;
  // Quota transparency (2026-09-20): shown on PackageGrid + ReviewModal
  // so a member sees, before paying, how much member price is left and
  // where a partial discount stops (ADR-027 2026-12-07 addendum).
  // In this region only (ADR-154 PR 7b addendum, point 13).
  const quotaRemaining = activeSession?.quotaRemaining ?? null;
  const membershipElsewhere = activeSession?.membershipElsewhere ?? null;
  const quotaResetsAt = activeSession?.quotaResetsAt ?? null;

  useEffect(() => {
    if (!membershipToken) return;
    // The server already resolved this exact token in the RSC pass
    // (MemberAwareOrderForm) — nothing to re-fetch. This effect now only
    // fires when the live cookie token has diverged from the SSR one
    // (the visitor signed in or out *while on this page*).
    if (membershipToken === ssrMembershipToken) return;

    let cancelled = false;
    getGamePackages(game.slug, membershipToken)
      .then((fetched) => {
        if (!cancelled) setPersonalized({ token: membershipToken, slug: game.slug, packages: fetched });
      })
      .catch(() => {
        // Personalization is a display nicety, not the checkout path
        // (ORD-9) — a failed re-fetch just leaves the anonymous anchor
        // pricing on screen rather than breaking the order flow.
      });
    getMe(membershipToken)
      .then((me) => {
        if (!cancelled) {
          setMemberSession({
            token: membershipToken,
            tierName: me.membership?.tierName ?? null,
            email: me.email,
            ...memberQuotaView(me.membership, region.code),
            quotaResetsAt: me.membership?.quotaResetsAt ?? null,
          });
        }
      })
      .catch(() => {
        if (!cancelled) setMemberSession({ token: membershipToken, tierName: null, email: null, quotaRemaining: null, membershipElsewhere: null, quotaResetsAt: null });
      });
    return () => {
      cancelled = true;
    };
  }, [membershipToken, game.slug, ssrMembershipToken]);

  // ADR-141 (item 187 PR 4a): a Night Market card's Buy opens this page with
  // the card and its package. The card rides along to the preview and the
  // checkout; the server judges it (owner, week, package) and prices it.
  // ADR-123 2026-12-14 addendum: `?package=` alone picks the package too
  // (the status page's Try Again), checked against this game's packages.
  const searchParams = useSearchParams();
  const nightMarketCardId = Number(searchParams.get("nm_card")) || null;
  const packageParam = Number(searchParams.get("package")) || null;
  const nightMarketPackageId = nightMarketCardId ? packageParam : null;
  const [selectedPackageId, setSelectedPackageId] = useState<number | null>(
    packageParam !== null && initialPackages.some((p) => p.id === packageParam) ? packageParam : null,
  );
  // The card is for one package: picking another drops it (a normal order).
  const nightMarketCard = nightMarketCardId !== null && selectedPackageId === nightMarketPackageId ? nightMarketCardId : null;
  // ADR-151 decision 5: the checkout funnel. Each event has one firing point.
  const trackOnce = useOncePerVisit();
  const trackItem = (packageName?: string): TrackItem => ({
    gameSlug: game.slug,
    gameName: game.name,
    packageName,
    kind: nightMarketCard !== null ? "night_market" : "topup",
  });
  useEffect(() => {
    trackOnce("view_item", () => track({ name: "view_item", item: { gameSlug: game.slug, gameName: game.name, kind: "topup" }, currency: region.currency }));
    // A package that arrives already chosen (a Night Market card, a Try
    // Again): no click runs handleSelectPackage, so its add_to_cart is sent here.
    const preselected = initialPackages.find((p) => p.id === packageParam);
    if (preselected) {
      const kind = nightMarketCardId !== null && packageParam === nightMarketPackageId ? "night_market" : "topup";
      trackOnce("add_to_cart", () =>
        track({ name: "add_to_cart", item: { gameSlug: game.slug, gameName: game.name, packageName: preselected.name, kind }, value: toMajor(preselected.price), currency: preselected.price.currency }),
      );
    }
    // Once per mount (one visit); the guard also absorbs a StrictMode re-run.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  // What begin_checkout and add_payment_info carry, read from handlers
  // (openReview is memoized with no deps). Kept current by an effect below once the preview
  // total is known; the value is the total the server previewed.
  const checkoutSnapshotRef = useRef<{ item: TrackItem; value: number; currency: string; coupon: string | null; paymentType: string | null } | null>(null);
  const step1Ref = useRef<HTMLDivElement>(null);
  const step3Ref = useRef<HTMLDivElement>(null);
  // Brings a step into view without a manual scroll — mobile/tablet only
  // (< lg, the same breakpoint the layout itself switches on): desktop's
  // two-column layout already keeps the steps and the sidebar in view side
  // by side, so a scroll jump there would be an unrequested, more jarring
  // surprise for a mouse-driven visitor. Scrolls by a manually computed
  // offset, not bare `scrollIntoView`, because the sticky `SiteHeader`
  // would otherwise sit on top of and hide the step's own title. Skipped
  // for a visitor who has asked the OS to reduce motion.
  function scrollToStep(ref: React.RefObject<HTMLDivElement | null>) {
    if (window.matchMedia("(min-width: 1024px)").matches) return;
    const target = ref.current;
    if (!target) return;
    const headerHeight = document.querySelector("header")?.getBoundingClientRect().height ?? 0;
    const top = target.getBoundingClientRect().top + window.scrollY - headerHeight - 12;
    const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    window.scrollTo({ top, behavior: reduceMotion ? "auto" : "smooth" });
  }
  // ADR-123 decision 5: the Game ID Checker's "Top up now" prefills the
  // ID (and server or zone). Only prefilled: the customer still presses
  // Verify, so opening a link never costs a provider call.
  // ADR-125: a login game never reads a Player ID from the URL.
  const loginGame = isLoginGame(game);
  const [playerId, setPlayerIdRaw] = useState(() => (loginGame ? "" : (searchParams.get("player_id") ?? "").slice(0, 64)));
  const [serverId, setServerIdRaw] = useState(() => (game.extraField ? (searchParams.get("server_id") ?? "").slice(0, 64) : ""));
  const [step1Continued, setStep1Continued] = useState(false);
  // Picking a package brings Step 3 (and the membership promo card right
  // below it) into view. A package can be picked before the ID is verified
  // (the list is open to browse); Step 3 stays locked until both are done,
  // so the scroll to Step 3 waits for Step 1 (below).
  useEffect(() => {
    if (selectedPackageId === null || !step1Continued) return;
    scrollToStep(step3Ref);
  }, [selectedPackageId, step1Continued]);
  // ADR-125 decision 32 + ADR-124 decision 8: React state only, never storage.
  const [credentials, setCredentials] = useState<Record<string, string>>({});
  const [credentialConsent, setCredentialConsentRaw] = useState(false);
  const [verifying, setVerifying] = useState(false);
  const [verifyError, setVerifyError] = useState<string | null>(null);
  const [validationResult, setValidationResult] = useState<ValidatePlayerResult | null>(null);

  const [channelCode, setChannelCode] = useState<string | null>(null);
  const [bankCode, setBankCode] = useState<string | null>(null);

  const [customerEmail, setCustomerEmail] = useState("");
  const [customerName, setCustomerName] = useState("");
  const [customerPhone, setCustomerPhone] = useState<Phone>(() => emptyPhone(REGIONS[region.code].phoneCountry));

  // ADR-068 decision 16: a signed-in member's contact email is their
  // verified membership email, full stop — shown locked so an order can
  // never land under a mistyped address the member won't see in their
  // /membership history, and the backend enforces the same bind anyway.
  // Derived (not synced into state) to match the token-keyed read-back
  // pattern used for `personalized`/`memberSession` above. Name and
  // phone stay editable — a member legitimately tops up for others.
  const emailLocked = memberEmail !== null;
  const contactEmail = memberEmail ?? customerEmail;

  const [reviewOpen, setReviewOpen] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  // ADR-071 PR3 — once a checkout succeeds we are leaving this page for
  // CHIP (or the order-status page). This stays true through that
  // navigation so the "Taking you to payment…" overlay covers the gap
  // rather than the page appearing to hang.
  const [redirecting, setRedirecting] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);
  // One key per Review Modal open, reused across every resubmit within
  // that same open (double-click, retry-after-error) — a fresh open
  // gets a fresh key, so an unrelated later purchase is never
  // collapsed into an earlier one.
  const idempotencyKeyRef = useRef<string | null>(null);

  // ADR-024 2026-10-04 addendum: bumped when the backend answers
  // `checkout_closed` (the voucher/quota reservation lost a race, or the
  // attempt already failed). It remounts the Review Modal (clearing its
  // applied voucher) and forces a totals re-fetch: a quota-only loss
  // changes the price without changing any other key input.
  const [checkoutAttempt, setCheckoutAttempt] = useState(0);

  // ADR-024 — set by ReviewModal's own Apply button, read back here so
  // the final POST /api/checkout can include it. Reset on every fresh
  // Review Modal open, same reasoning as the idempotency key: an
  // unrelated later purchase must never inherit an earlier attempt's
  // applied voucher.
  const [voucherCode, setVoucherCode] = useState<string | null>(null);

  // Item 63: the backend rejects a replayed key whose payload differs
  // (`idempotency_mismatch`). Applying or removing a voucher makes it a
  // different request, so it gets its own key.
  const changeVoucher = useCallback((code: string | null) => {
    idempotencyKeyRef.current = crypto.randomUUID();
    setVoucherCode(code);
  }, []);

  // ADR-118: the applied KOL promo code. The totals preview below is what
  // validates it (the server's new-customer rule needs email, phone and the
  // player account); a refusal there clears it and shows the reason.
  // Kept across Review Modal opens: unlike a voucher it is not tied to
  // one attempt. A change gets its own idempotency key, as a voucher does.
  const [promoCode, setPromoCode] = useState<string | null>(null);
  const [promoError, setPromoError] = useState<string | null>(null);
  const changePromo = useCallback((code: string | null) => {
    idempotencyKeyRef.current = crypto.randomUUID();
    setPromoError(null);
    setPromoCode(code);
  }, []);

  // useCallback so the memoized OrderSummarySidebar isn't re-rendered
  // just because OrderForm re-rendered (ADR-071 PR2).
  const openReview = useCallback(() => {
    const snapshot = checkoutSnapshotRef.current;
    if (snapshot) trackOnce("begin_checkout", () => track({ name: "begin_checkout", ...snapshot }));
    idempotencyKeyRef.current = crypto.randomUUID();
    setVoucherCode(null);
    try {
      const saved = localStorage.getItem("pg_guest_contact");
      if (saved) {
        const parsed = JSON.parse(saved);
        if (parsed.email && typeof parsed.email === "string") setCustomerEmail((prev) => prev || parsed.email);
        if (parsed.name && typeof parsed.name === "string") setCustomerName((prev) => prev || parsed.name);
        const phone = savedPhone(parsed.phone, parsed.phoneCountry);
        if (phone) setCustomerPhone((prev) => (prev.number ? prev : phone));
      }
    } catch {
      // safe fallback
    }
    setReviewOpen(true);
  }, [trackOnce]);

  // Stable identity so ReviewModal's focus-trap effect (keyed on `open`)
  // isn't handed a fresh `onClose` on every keystroke in its contact
  // fields — see the effect's own comment in ReviewModal.
  const closeReview = useCallback(() => setReviewOpen(false), []);

  const selectedPackage = packages.find((p) => p.id === selectedPackageId) ?? null;
  const selectedChannel = paymentChannels.find((c) => c.channelCode === channelCode) ?? null;

  // ADR-055: the upsell card always promotes Tier 2 (the top tier). For
  // a member, `packages` above is personalized to their own tier, so the
  // card's Tier 2 number must come from the anonymous SSR anchor instead —
  // `initialPackages` carries the "best tier" (highest discount) member
  // price on every package. null when membership is off / no anchor.
  const selectedTier2MemberPrice = selectedPackage
    ? initialPackages.find((p) => p.id === selectedPackage.id)?.memberPrice ?? null
    : null;

  // ADR-055 decision 2/5: the promo card lives as its own card below the
  // Order Summary card (separate rounded card, not a section inside it).
  // It promotes the top tier specifically (highest discount — robust
  // against admin renaming a tier's `name`), appears only once a package
  // is selected, and hides entirely when the visitor is already on that
  // top tier (nothing left to upsell) or when membership is off (no
  // plans, no Tier 2 anchor price).
  const topTier =
    membershipPlans.length > 0 ? membershipPlans.reduce((a, b) => (b.discountPercent > a.discountPercent ? b : a)) : null;
  const showMembershipUpsell =
    selectedPackage !== null && topTier !== null && selectedTier2MemberPrice !== null && activeTierName !== topTier.name
    // A Night Market card is already this order's discount; no upsell beside it.
    && nightMarketCard === null;

  // Bug fix, 2026-08-30: Order Summary/Review Modal used to compute
  // "Total" as just `package price - voucher discount`, silently
  // omitting the transaction fee the real charge always includes.
  // Fetches the real breakdown (CheckoutTotalService, via
  // previewCheckoutTotal()) once a package is chosen. Before a channel is
  // picked it has no fee, but gives the fee base the picker greys methods
  // against (ADR-022 2026-12-11 PayLater addendum, decision 9); the summary
  // shows a breakdown only once a channel is picked. Keyed by every input that affects the result
  // (rather than resetting state synchronously in the effect) so a
  // stale preview is never shown mid-refetch or after a selection
  // changes back.
  // What the summary and review show for the account: the identifier
  // only, never a secret field. Also the player account a promo is checked
  // against (ADR-118 V5).
  const accountLabel = loginGame ? (game.credentialFields.find((f) => f.isIdentifier)?.label ?? "Login") : "Player ID";
  const accountValue = loginGame ? loginIdentifier(game.credentialFields, credentials) : playerId;
  const promoServerId = game.extraField ? serverId : "";

  const totalPreviewKey =
    selectedPackage
      ? JSON.stringify([selectedPackage.id, channelCode, voucherCode, promoCode, accountValue, promoServerId, membershipToken, contactEmail, customerPhone, checkoutAttempt, nightMarketCard])
      : null;
  const [totalPreview, setTotalPreview] = useState<{ key: string; result: CheckoutTotalPreview } | null>(null);
  const currentPreview = totalPreview && totalPreview.key === totalPreviewKey ? totalPreview.result : null;
  const preview = channelCode ? currentPreview : null;
  // The last fee base for this package, kept across a channel change so tiles don't flicker.
  const [methodFitState, setMethodFitState] = useState<{ packageId: number; fits: MethodFits } | null>(null);
  const fits = methodFitState && selectedPackage && methodFitState.packageId === selectedPackage.id ? methodFitState.fits : null;
  // Why a picked method was unselected (its minimum, decision 9).
  const [channelNote, setChannelNote] = useState<string | null>(null);
  useEffect(() => {
    checkoutSnapshotRef.current = selectedPackage
      ? {
          item: trackItem(selectedPackage.name),
          value: preview ? toMajor(preview.final_amount_money) : toMajor(selectedPackage.price),
          currency: preview ? preview.final_amount_money.currency : selectedPackage.price.currency,
          coupon: promoCode,
          paymentType: selectedChannel?.label ?? null,
        }
      : null;
  });
  // The key of a preview that failed (network, timeout): the Review Modal
  // then says so instead of showing "Checking…" for an applied promo forever.
  const [failedPreviewKey, setFailedPreviewKey] = useState<string | null>(null);

  useEffect(() => {
    if (!totalPreviewKey || !selectedPackage) return;

    let cancelled = false;
    // ADR-071 PR2: 150ms debounce — browsing packages, or typing in the
    // Review Modal's email/phone (a voucher makes those part of the
    // key), shouldn't fire a `previewCheckoutTotal` round trip per
    // keystroke. A dep change within the window clears the pending call.
    // A voucher or a promo is matched against who is buying.
    const withContact = voucherCode !== null || promoCode !== null;
    const timer = setTimeout(() => {
      previewCheckoutTotal(
        {
          game_id: game.id,
          package_id: selectedPackage.id,
          channel_code: channelCode ?? undefined,
          voucher_code: voucherCode ?? undefined,
          customer_email: withContact ? contactEmail : undefined,
          ...(withContact ? phoneFields(customerPhone) : {}),
          promo_code: promoCode ?? undefined,
          night_market_card_id: nightMarketCard ?? undefined,
          player_id: promoCode ? accountValue : undefined,
          server_id: promoCode && promoServerId ? promoServerId : undefined,
        },
        membershipToken ?? undefined,
      )
        .then((result) => {
          if (cancelled) return;
          setTotalPreview({ key: totalPreviewKey, result });
          setMethodFitState({ packageId: selectedPackage.id, fits: methodFits(result.methods) });
          // Decision 7: the total after discounts fell under the picked method's minimum.
          const picked = paymentChannels.find((c) => c.channelCode === channelCode);
          if (picked && !result.channel_allowed) {
            setChannelCode(null);
            setChannelNote(belowMinimumNote(picked));
          }
        })
        .catch((err) => {
          // ADR-118: a refused promo is dropped with its reason, so the
          // total shown is again the one checkout will charge.
          if (!cancelled && err instanceof ApiError && err.errors?.promo_code) {
            idempotencyKeyRef.current = crypto.randomUUID();
            // The note promised a saving this customer won't get.
            if (promoCode) dismissPromoNote(promoCode);
            setPromoCode(null);
            setPromoError(err.errors.promo_code[0]);
          } else if (!cancelled) {
            setFailedPreviewKey(totalPreviewKey);
          }
          // Otherwise a failed preview just leaves the sidebar/modal without
          // a fee breakdown (falls back to package-price-only display) rather
          // than blocking the order flow — the real charge is still
          // computed correctly server-side at checkout regardless (ORD-9).
        });
    }, 150);

    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [totalPreviewKey, game.id, selectedPackage, channelCode, voucherCode, promoCode, nightMarketCard, accountValue, promoServerId, membershipToken, contactEmail, customerPhone, paymentChannels]);

  // Editing the ID after Step 1 was completed invalidates that
  // completion — re-lock downstream steps rather than trust stale state.
  function updatePlayerId(value: string) {
    setPlayerIdRaw(value);
    if (step1Continued) {
      setStep1Continued(false);
      setValidationResult(null);
    }
  }
  function updateCredential(key: string, value: string) {
    setCredentials((prev) => ({ ...prev, [key]: value }));
    if (step1Continued) setStep1Continued(false);
  }
  function setCredentialConsent(value: boolean) {
    setCredentialConsentRaw(value);
    if (!value && step1Continued) setStep1Continued(false);
  }
  function updateServerId(value: string) {
    setServerIdRaw(value);
    if (step1Continued) {
      setStep1Continued(false);
      setValidationResult(null);
    }
  }

  // `zone` = the "Switch to X" button on a wrong_zone result: pick that
  // zone and verify again in one click.
  async function handleVerify(zone?: string) {
    if (zone !== undefined) updateServerId(zone);
    setVerifying(true);
    setVerifyError(null);
    setValidationResult(null);
    try {
      const result = await validatePlayer(game.id, playerId, game.extraField ? (zone ?? serverId) : undefined);
      setValidationResult(result);
      track({ name: "player_check", gameSlug: game.slug, result: result.status });
      if (result.status === "valid") setStep1Continued(true);
    } catch (err) {
      track({ name: "player_check", gameSlug: game.slug, result: "error" });
      setVerifyError(
        err instanceof ApiError
          ? err.message
          : "Couldn't reach the validation service. Please try again in a moment.",
      );
    } finally {
      setVerifying(false);
    }
  }

  const step2Complete = selectedPackage !== null;
  // Step 3 needs both: a package can be picked before the ID is verified.
  const step3Open = step1Continued && step2Complete;
  const step3Complete = channelCode !== null;
  // A package tapped before the ID is verified is kept; on a phone the page
  // scrolls up to Step 1 so the customer fills the ID in next.
  function handleSelectPackage(id: number) {
    const picked = packages.find((p) => p.id === id);
    if (picked) trackOnce("add_to_cart", () => track({ name: "add_to_cart", item: trackItem(picked.name), value: toMajor(picked.price), currency: picked.price.currency }));
    setSelectedPackageId(id);
    if (!step1Continued) scrollToStep(step1Ref);
  }
  const readyForReview = step1Continued && step2Complete && step3Complete;
  // ADR-131: the steps can all be done and the store still cannot take the payment.
  const canPay = readyForReview && paymentsEnabled;

  const steps: StepInfo[] = [
    { label: loginGame ? "Enter Login" : "Enter ID", state: step1Continued ? "done" : "active" },
    { label: "Choose Package", state: step1Continued && step2Complete ? "done" : step1Continued ? "active" : "pending" },
    { label: "Payment Method", state: step3Complete ? "done" : step3Open ? "active" : "pending" },
  ];

  async function handleConfirmPayment() {
    if (!selectedPackage || !channelCode) return;

    // ADR-044 decision 4 — client-side UX only, never a security
    // boundary; CreateCheckoutRequest is still sole authority server-side.
    // Catches a malformed email/name/phone before the round trip instead
    // of after, using the same rules as the backend FormRequest.
    const contact = CheckoutContactSchema.safeParse({
      customer_email: contactEmail,
      customer_name: customerName,
      ...phoneFields(customerPhone),
    });
    if (!contact.success) {
      setSubmitError(contact.error.issues[0]?.message ?? "Check your contact details and try again.");
      return;
    }

    setSubmitting(true);
    setSubmitError(null);
    try {
      const result = await submitCheckout({
        game_id: game.id,
        package_id: selectedPackage.id,
        customer_email: contact.data.customer_email,
        customer_name: contact.data.customer_name,
        customer_phone: contact.data.customer_phone,
        customer_phone_country: contact.data.customer_phone_country,
        ...(loginGame
          ? { credentials, credential_consent: credentialConsent }
          : { player_id: playerId, server_id: game.extraField ? serverId : undefined }),
        channel_code: channelCode,
        fpx_bank_code: bankCode ?? undefined,
        idempotency_key: idempotencyKeyRef.current ?? crypto.randomUUID(),
        voucher_code: voucherCode ?? undefined,
        promo_code: promoCode ?? undefined,
        night_market_card_id: nightMarketCard ?? undefined,
        // CHIP needs these for its hosted checkout page (FPX, DuitNow QR)
        // — where it sends the customer back to after they pay. We do not
        // have the order_number yet at this point (only the backend does,
        // right before it calls CHIP) — this generic URL is only a fallback:
        // CheckoutService::requestPayment() overwrites it server-side
        // with the real /order/status/{order_number} once the Order
        // exists, so the customer lands straight on their own order
        // instead of the general lookup page.
        // ADR-151 decision 12: attribution context (owned brands keep it 30 days).
        tracking: trackingContext(),
        channel_properties: {
          success_return_url: `${window.location.origin}/track-order`,
          failure_return_url: `${window.location.origin}/track-order`,
        },
      }, getMembershipToken() ?? undefined);

      if (promoCode) forgetPromoCode();
      const redirectUrl = extractCheckoutRedirectUrl(result.payment_actions);
      setRedirecting(true);
      // ADR-151 decisions 5 and 7: only after the order exists; an
      // idempotent repeat returns the same order and is not counted again.
      const snapshot = checkoutSnapshotRef.current;
      if (snapshot) {
        trackOnce(`add_payment_info:${result.order_number}`, () =>
          track({ name: "add_payment_info", ...snapshot, orderNumber: result.order_number }),
        );
        markCheckoutHere(result.order_number, snapshot.item.kind, snapshot.coupon);
      }
      await beforeLeaving();
      if (redirectUrl) {
        window.location.assign(redirectUrl);
      } else {
        router.push(`/order/status/${encodeURIComponent(result.order_number)}`);
      }
    } catch (err) {
      if (err instanceof ApiError && err.code === "checkout_closed") {
        // A fresh attempt: new key (the old one is bound to the closed
        // order), no voucher, re-priced. Ordinary errors keep the key so
        // a double-click or timeout retry still can't charge twice.
        idempotencyKeyRef.current = crypto.randomUUID();
        setVoucherCode(null);
        setCheckoutAttempt((n) => n + 1);
      }
      setSubmitError(
        err instanceof ApiError
          ? err.message
          : "Couldn't reach checkout. Please try again in a moment.",
      );
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="grid gap-5 lg:grid-cols-[1fr_360px] lg:items-start">
      <div className="flex flex-col gap-5">
        {!paymentsEnabled && <PaymentsUnavailableNotice />}
        <Stepper steps={steps} />

        <div ref={step1Ref}>
        <StepCard number={1} title="Enter Your Account Info" locked={false}>
          <Step1AccountInfo
            game={game}
            playerId={playerId}
            setPlayerId={updatePlayerId}
            serverId={serverId}
            setServerId={updateServerId}
            onVerify={handleVerify}
            onContinue={() => setStep1Continued(true)}
            verifying={verifying}
            verifyError={verifyError}
            result={validationResult}
            credentials={credentials}
            setCredential={updateCredential}
            credentialConsent={credentialConsent}
            setCredentialConsent={setCredentialConsent}
          />
        </StepCard>
        </div>

        <StepCard number={2} title="Choose Package" locked={!step1Continued} browsable lockHint="Browse the prices now. Tap a package to pick it, then enter your ID in Step 1.">
          {nightMarketCard !== null && selectedPackage && (
            <p className="mb-3 rounded-md border-2 border-ink bg-primary-fixed px-3 py-2 text-[13px] text-on-primary-fixed">
              Your Night Market card is on {selectedPackage.name}. Its price shows in Order Review.
            </p>
          )}
          {nightMarketCardId !== null && nightMarketPackageId !== null && !packages.some((p) => p.id === nightMarketPackageId) && (
            <p className="mb-3 rounded-md border-2 border-ink bg-surface-container px-3 py-2 text-[13px] text-on-surface-variant">
              This Night Market card&apos;s package isn&apos;t available right now.
            </p>
          )}
          <PackageGrid
            packages={packages}
            selectedId={selectedPackageId}
            onSelect={handleSelectPackage}
            quotaRemaining={quotaRemaining}
            quotaResetsAt={quotaResetsAt}
            membershipElsewhere={membershipElsewhere}
          />
          {packages.length === 0 && <p className="text-sm text-on-surface-variant">No packages available for this game yet.</p>}
        </StepCard>

        <div ref={step3Ref}>
        <StepCard number={3} title="Choose Payment Method" locked={!step3Open} lockHint={step2Complete ? "Complete Step 1 first" : "Choose a package first"}>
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
      </div>

      <div className="flex flex-col gap-5 lg:sticky lg:top-20">
        {/* The desktop summary. On mobile it's replaced by the sticky
          * bottom bar below — the customer never has to scroll past 60
          * packages to find the total and the CTA (ADR-071 PR3). */}
        <div className="hidden lg:block">
          <OrderSummarySidebar
            game={game}
            selectedPackage={selectedPackage}
            preview={preview}
            playerId={accountValue}
            playerLabel={accountLabel}
            serverId={game.extraField ? serverId : ""}
            ready={canPay}
            onReview={openReview}
          />
        </div>
        {showMembershipUpsell && topTier && selectedPackage && selectedTier2MemberPrice !== null && (
          <MembershipPromoCard
            plan={topTier}
            packageName={selectedPackage.name}
            sellingPrice={selectedPackage.price}
            memberPrice={selectedTier2MemberPrice}
            activeTierName={activeTierName}
          />
        )}
      </div>

      {/* Sticky mobile summary bar — always in reach, no scrolling to
        * the bottom of the package list to find the total or the CTA
        * (ADR-071 PR3). Replaces the bottom nav on this route. */}
      <div className="fixed inset-x-0 bottom-0 z-50 border-t-2 border-ink bg-surface-container-lowest px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] neo-lg lg:hidden">
        <div className="mx-auto flex max-w-[560px] items-center gap-3">
          <div className="min-w-0 flex-1">
            <p className="font-display text-[10px] font-bold uppercase tracking-wide text-on-surface-variant">Total</p>
            <p className="font-mono text-lg font-bold text-primary-on-surface">
              {preview ? preview.final_amount_money.display : (selectedPackage?.price.display ?? formatMoney(0, region.currency))}
            </p>
          </div>
          <Button onClick={openReview} disabled={!canPay} size="sm" className="shrink-0">
            {!paymentsEnabled ? "Unavailable" : readyForReview ? "Review & Pay" : "Complete steps"}
          </Button>
        </div>
      </div>

      {/* Mounted only while open, so a reopened modal starts from OrderForm's
        * state (a voucher is cleared on every open) instead of showing a
        * voucher it would no longer send. */}
      {selectedPackage && selectedChannel && reviewOpen && (
        <ReviewModal
          key={checkoutAttempt}
          open={reviewOpen}
          onClose={closeReview}
          game={game}
          pkg={selectedPackage}
          preview={preview}
          playerId={accountValue}
          playerLabel={accountLabel}
          loginGame={loginGame}
          serverId={game.extraField ? serverId : ""}
          channelLabel={selectedChannel.label}
          customerEmail={contactEmail}
          setCustomerEmail={setCustomerEmail}
          emailLocked={emailLocked}
          customerName={customerName}
          setCustomerName={setCustomerName}
          customerPhone={customerPhone}
          setCustomerPhone={setCustomerPhone}
          submitting={submitting}
          submitError={submitError}
          onConfirm={handleConfirmPayment}
          onVoucherChange={changeVoucher}
          promoCode={promoCode}
          previewFailed={failedPreviewKey !== null && failedPreviewKey === totalPreviewKey}
          promoError={promoError}
          // ADR-141 decision 17: no promo code with a card, so no promo field.
          onPromoChange={nightMarketCard === null ? changePromo : undefined}
          nightMarket={nightMarketCard !== null}
          promoPlayerId={accountValue}
          promoServerId={promoServerId}
          showMembershipUpsell={showMembershipUpsell}
          topTierMemberPrice={selectedTier2MemberPrice}
          // Bug found live-testing: `activeSession` is set for anyone with
          // a *verified* membership-session token, which exists before a
          // real paid tier does (email OTP verification vs. actually
          // subscribing are separate steps) — `activeTierName` is only
          // non-null once a real Membership row (with a plan) exists, so
          // it's the correct "is this an active paying member" check.
          isMember={activeTierName !== null}
          quotaRemaining={quotaRemaining}
        />
      )}

      {redirecting && (
        <div
          className="fixed inset-0 z-[70] flex flex-col items-center justify-center gap-4 bg-surface/95 backdrop-blur-sm"
          role="status"
          aria-live="polite"
        >
          <span
            className="h-10 w-10 animate-spin rounded-full border-[3px] border-ink border-t-transparent"
            aria-hidden="true"
          />
          <p className="font-display text-lg font-bold uppercase tracking-tight">Taking you to payment…</p>
          <p className="text-sm text-on-surface-variant">Please don&apos;t close this window.</p>
        </div>
      )}
    </div>
  );
}
