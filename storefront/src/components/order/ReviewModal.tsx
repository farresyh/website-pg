"use client";

import { SecurePaymentNote } from "@/components/payment/PaymentMarks";
import type { JokiSelection } from "@/lib/joki";
import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { ArrowRight, Crown, X } from "@phosphor-icons/react/dist/ssr";
import Button from "@/components/ui/Button";
import PhoneInput from "@/components/ui/PhoneInput";
import { isPossiblePhone, type Phone } from "@/lib/phone";
import { ApiError } from "@/lib/api-client";
import { previewVoucher, type VoucherPreviewResult } from "@/lib/vouchers";
import { rememberedPromoCode } from "@/lib/promo";
import type { CheckoutTotalPreview } from "@/lib/checkout";
import type { Game, GamePackage } from "@/lib/catalog";
import { formatIn, formatMoney, moneyOr, toMinor } from "@/lib/money";

interface ReviewModalProps {
  open: boolean;
  onClose: () => void;
  game: Game;
  pkg: GamePackage;
  /** Real breakdown from CheckoutTotalService (bug fix, 2026-08-30) — null while a fresh preview is in flight. */
  preview: CheckoutTotalPreview | null;
  playerId: string;
  /** ADR-125: "Player ID", or a login game's identifier label. Secret fields are never passed here. */
  playerLabel?: string;
  loginGame?: boolean;
  serverId: string;
  channelLabel: string;
  customerEmail: string;
  setCustomerEmail: (value: string) => void;
  /** ADR-068 decision 16 — a signed-in member's email is fixed to their verified membership address. */
  emailLocked?: boolean;
  customerName: string;
  setCustomerName: (value: string) => void;
  /** ADR-116 2026-12-13 addendum: the number and the country it is read in. */
  customerPhone: Phone;
  setCustomerPhone: (value: Phone) => void;
  submitting: boolean;
  submitError: string | null;
  onConfirm: () => void;
  /** ADR-024 — the applied voucher's code, or null once cleared/removed. */
  onVoucherChange: (code: string | null) => void;
  /** ADR-055 second touchpoint (design preview) — same `showMembershipUpsell` gate OrderForm already computes for the sidebar card: false/omitted hides the strip entirely (no plans, or the visitor is already on the top tier). */
  showMembershipUpsell?: boolean;
  /** The top tier's member price for this package, RM — same value the sidebar card promotes. */
  topTierMemberPriceRm?: number | null;
  /** 2026-09-20 quota transparency: true once we know this visitor is a signed-in member (any tier). */
  isMember?: boolean;
  /** The member's remaining monthly quota, RM — says before "Confirm & Pay" where a partial member discount stops. */
  quotaRemainingRm?: number | null;
  /** ADR-126: a joki order's climb — the voucher preview prices it like checkout. */
  joki?: JokiSelection;
  /** ADR-118: the applied KOL promo code (OrderForm's totals preview validates it), its refusal, and the setter. Omitted on the joki form: no promo there (V2). */
  promoCode?: string | null;
  /** The totals preview for the current inputs failed (network, timeout), so a promo can't be confirmed yet. */
  previewFailed?: boolean;
  promoError?: string | null;
  onPromoChange?: (code: string | null) => void;
  /** The player account the promo's new-customer rule checks, also sent with a voucher preview. */
  promoPlayerId?: string;
  promoServerId?: string;
  /** ADR-141: paying with a Night Market card (the price row shows the card's saving; no promo field). */
  nightMarket?: boolean;
}

const fieldClass =
  "min-h-11 rounded-md border-2 border-ink bg-surface-container-lowest px-3.5 text-sm text-on-surface placeholder:text-outline focus:border-secondary focus:outline-none";
const inputClass = `${fieldClass} w-full`;
const labelClass = "mb-1.5 block font-display text-[13px] font-bold";

/**
 * Last checkpoint before money moves — recap + contact details (the
 * reference kept an editable "receipt destination" field here; this
 * makes email/name/phone genuinely required inputs in that same spot,
 * rather than a prefilled example) + a T&C checkbox that actually
 * gates "Confirm & Pay". Desktop: centered dialog. Mobile: full-screen
 * sheet. Renders only while `open`, so its scroll position/focus
 * resets fresh every time it's reopened.
 *
 * Phone is required (not just email/name), 2026-07-30: Gamevion's
 * order endpoint rejects delivery with no phone number even though our
 * own checkout previously treated it as optional — see
 * CreateCheckoutRequest.php's doc comment and docs/adr.md's ADR-006
 * addendum for the real production order that surfaced this.
 */
export default function ReviewModal({
  open,
  onClose,
  game,
  pkg,
  preview,
  playerId,
  playerLabel = "Player ID",
  loginGame = false,
  serverId,
  channelLabel,
  customerEmail,
  setCustomerEmail,
  emailLocked = false,
  customerName,
  setCustomerName,
  customerPhone,
  setCustomerPhone,
  submitting,
  submitError,
  onConfirm,
  onVoucherChange,
  showMembershipUpsell = false,
  topTierMemberPriceRm = null,
  isMember = false,
  quotaRemainingRm = null,
  joki,
  promoCode = null,
  previewFailed = false,
  promoError = null,
  onPromoChange,
  promoPlayerId = "",
  promoServerId = "",
  nightMarket = false,
}: ReviewModalProps) {
  const [tcChecked, setTcChecked] = useState(false);
  const [rememberMe, setRememberMe] = useState(true);

  const [voucherCode, setVoucherCode] = useState("");
  const [applying, setApplying] = useState(false);
  const [voucherError, setVoucherError] = useState<string | null>(null);
  const [appliedVoucher, setAppliedVoucher] = useState<{ code: string; result: VoucherPreviewResult } | null>(null);

  // ADR-118 2026-11-07 addendum: a KOL link's code is prefilled, then applied
  // once the contact details are in, because the server's new-customer rule
  // needs them. Paying without it was too easy: the pay button stays on screen
  // with the full price while the field sits below it on a phone. A code the
  // customer types still takes Apply.
  const [linkCode] = useState(() => rememberedPromoCode() ?? "");
  const [promoInput, setPromoInput] = useState(linkCode);
  const [promoOpen, setPromoOpen] = useState(() => promoInput.length > 0);
  const [promoHint, setPromoHint] = useState<string | null>(null);
  const autoTriedFor = useRef<string | null>(null);

  function handleConfirmWithRemember() {
    try {
      if (rememberMe) {
        localStorage.setItem(
          "pg_guest_contact",
          JSON.stringify({
            name: customerName,
            email: customerEmail,
            phone: customerPhone.number,
            phoneCountry: customerPhone.country,
          }),
        );
      } else {
        localStorage.removeItem("pg_guest_contact");
      }
    } catch {
      // safe fallback if storage blocked
    }
    onConfirm();
  }

  const sheetRef = useRef<HTMLDivElement>(null);

  // The focus-trap effect below must run only on open/close — never
  // because a callback prop changed identity. `onClose` is read through
  // a ref so an unmemoized parent callback (OrderForm re-renders on every
  // keystroke in the contact fields) can't retrigger the effect, which
  // would call `sheetRef.current?.focus()` again and yank focus out of
  // the input the user is typing in.
  const onCloseRef = useRef(onClose);
  useEffect(() => {
    onCloseRef.current = onClose;
  });

  // ADR-071 PR3 — this is the last checkpoint before money moves, so it
  // gets real dialog discipline: body scroll lock, Esc to close, focus
  // moved into the sheet and trapped within it, focus restored on close.
  const FOCUSABLE =
    'a[href],button:not([disabled]),input:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
  useEffect(() => {
    if (!open) return;

    const previouslyFocused = document.activeElement as HTMLElement | null;
    const prevBodyOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";

    const visibleFocusable = () =>
      Array.from(sheetRef.current?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? []).filter(
        (el) => el.offsetParent !== null,
      );

    // Focus the sheet itself first — reading from the top, not dropped
    // into the middle at whatever the first input is.
    sheetRef.current?.focus();

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        onCloseRef.current();
        return;
      }
      if (event.key !== "Tab") return;
      const items = visibleFocusable();
      if (items.length === 0) return;
      const first = items[0];
      const last = items[items.length - 1];
      const active = document.activeElement;
      if (event.shiftKey && (active === first || active === sheetRef.current)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
      }
    };
    document.addEventListener("keydown", onKeyDown);

    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = prevBodyOverflow;
      previouslyFocused?.focus?.();
    };
  }, [open]);

  const contactReady = /^\S+@\S+\.\S+$/.test(customerEmail.trim()) && isPossiblePhone(customerPhone);
  // A member's price beats a promo (ADR-118 decision 4), and a voucher already
  // applied was quoted without one, so both stay the customer's own choice.
  const autoApply = onPromoChange && linkCode !== "" && promoInput === linkCode && promoCode === null && contactReady && !isMember && appliedVoucher === null;
  useEffect(() => {
    if (!autoApply) return;
    // Once per email and phone: a refusal must not retry forever, but a
    // corrected phone number gets its own try. Waits out the last keystroke.
    const contactKey = `${customerEmail.trim()}|${customerPhone.country}|${customerPhone.number.trim()}`;
    if (autoTriedFor.current === contactKey) return;
    const timer = setTimeout(() => {
      autoTriedFor.current = contactKey;
      onPromoChange(linkCode);
    }, 500);
    return () => clearTimeout(timer);
  }, [autoApply, customerEmail, customerPhone, linkCode, onPromoChange]);

  if (!open) return null;

  const canConfirm =
    tcChecked &&
    customerEmail.trim().length > 0 &&
    customerName.trim().length > 0 &&
    customerPhone.number.trim().length > 0 &&
    !submitting;

  async function handleApplyVoucher() {
    if (voucherCode.trim().length === 0) return;
    if (customerEmail.trim().length === 0) {
      setVoucherError("Enter your email address above first.");
      return;
    }

    setApplying(true);
    setVoucherError(null);
    try {
      const result = await previewVoucher(
        game.id,
        pkg.id,
        voucherCode.trim(),
        customerEmail,
        customerPhone,
        joki,
        promoCode ? { code: promoCode, playerId: promoPlayerId, serverId: promoServerId } : undefined,
      );
      setAppliedVoucher({ code: voucherCode.trim(), result });
      onVoucherChange(voucherCode.trim());
    } catch (err) {
      setAppliedVoucher(null);
      onVoucherChange(null);
      // ADR-118 V17: every voucher starts with VC-; anything else is likely a promo code.
      setVoucherError(
        onPromoChange && !/^vc-/i.test(voucherCode.trim())
          ? "That isn't a voucher code. If it's a promo code, enter it under Promo Code below."
          : err instanceof ApiError
            ? err.message
            : "Couldn't check that voucher. Please try again.",
      );
    } finally {
      setApplying(false);
    }
  }

  function handleApplyPromo() {
    const code = promoInput.trim().toUpperCase();
    if (code.length === 0 || !onPromoChange) return;
    if (/^vc-/i.test(code)) {
      setPromoHint("That's a voucher code. Enter it under Voucher Code above.");
      return;
    }
    if (customerEmail.trim().length === 0 || customerPhone.number.trim().length === 0) {
      setPromoHint("Enter your email address and phone number above first.");
      return;
    }
    setPromoHint(null);
    onPromoChange(code);
  }

  function handleRemovePromo() {
    setPromoInput("");
    setPromoHint(null);
    onPromoChange?.(null);
  }

  function handleRemoveVoucher() {
    setAppliedVoucher(null);
    setVoucherCode("");
    setVoucherError(null);
    onVoucherChange(null);
  }

  // Bug fix, 2026-08-30: only trust `memberPriceRm` as the real payable
  // total when the backend flagged it as personalized to this logged-in
  // member's own tier (CatalogController::publicPackage()) — otherwise
  // it's the anonymous "best tier" anchor and would misstate what a
  // guest (or an unresolved/lapsed member session) actually gets charged.
  // Only used as a fallback below while `preview` (the real
  // CheckoutTotalService breakdown, including the transaction fee) is
  // still loading — `preview.selling_price_sen` is already correctly
  // member-aware once it lands, no need to re-derive it here.
  // ADR-154 2026-12-14 4c addendum: every amount below is in minor units of
  // one currency, the one charged (the preview's, else the package's).
  const currency = preview?.final_amount_money?.currency ?? pkg.price.currency;
  const show = (minor: number) => formatIn(currency, minor);
  const isMemberPrice = pkg.memberPricePersonalized === true && pkg.memberPrice != null;
  const fallbackBase = isMemberPrice ? pkg.memberPrice!.minor : pkg.price.minor;
  const fallbackDiscount = appliedVoucher?.result.discount ?? 0;
  const fallbackPayable = Math.max(0, fallbackBase - fallbackDiscount);

  // Bug fix, 2026-08-30: the old "Total" here was `package price -
  // voucher discount`, silently missing the transaction fee the real
  // charge always adds — see CheckoutService::previewTotal()'s doc
  // comment. `preview` carries the real, fee-inclusive breakdown;
  // falls back to the old package-only math only while a fresh preview
  // hasn't landed yet (e.g. right after applying a voucher).
  const packagePrice = preview ? moneyOr(preview.selling_price_money, preview.selling_price_sen).minor : fallbackBase;
  const transactionFee = preview ? moneyOr(preview.transaction_fee_money, preview.transaction_fee_sen).minor : null;

  // Quota transparency (2026-09-20): the real, authoritative signal that
  // this order fell back to standard price — `member_discount_percent`
  // is null whenever `OrderPricingResolver::resolveMember()` returned
  // null, which for a signed-in member means no quota is left (ADR-027
  // 2026-12-07 addendum: a short quota still gets its share)
  // (the only other null-cause, "not a member", can't apply here since
  // `isMember` is already true). Only shown once `preview` has actually
  // loaded, so it never flashes based on stale/fallback pricing.
  const quotaFellBackToStandard = isMember && promoCode === null && preview !== null && preview.member_discount_percent === null;
  // Bug found live-testing this feature: `isMemberPrice` only reflects
  // the catalog's personalization flag, not whether quota actually held
  // at checkout — once the real `preview` lands, it (not the catalog
  // flag) is the source of truth for whether THIS order is really
  // charged at member price, so the "Member Price" row/strikethrough
  // never mislabels a quota-exceeded order that fell back to standard.
  const chargedAsMember = preview ? preview.member_discount_percent !== null : isMemberPrice;
  // ADR-027 2026-12-07 addendum: a member price above the remaining quota is
  // a partial one (a full one never exceeds it), so say where it stops.
  const memberPriceStopsAtQuota =
    chargedAsMember && promoCode === null && preview !== null && quotaRemainingRm != null
      && packagePrice > toMinor(quotaRemainingRm);
  const voucherDiscount = preview ? moneyOr(preview.voucher_discount_money, preview.voucher_discount_sen).minor : fallbackDiscount;
  // ADR-118 V4: the customer sees the RM saved, never the percentage.
  const promoSaved = preview && promoCode ? moneyOr(preview.promo_discount_money, preview.promo_discount_sen).minor : 0;
  const nightMarketSaved = preview && nightMarket ? moneyOr(preview.night_market_saving_money, preview.night_market_saving_sen).minor : 0;
  const promoChecking = promoCode !== null && preview === null && !previewFailed;
  // Decision 4 + the founder's option (a): a promo prices at the standard
  // price, never on top of member pricing. When this member's own price is
  // lower than the code's, say so, so they can remove the code.
  const memberPriceBeatsPromo =
    isMember && promoSaved > 0 && isMemberPrice && preview !== null
      && pkg.memberPrice!.minor < packagePrice - promoSaved;
  const payable = preview ? moneyOr(preview.final_amount_money, preview.final_amount_sen).minor : fallbackPayable;

  return (
    <div
      className="fixed inset-0 z-[60] flex items-end justify-center bg-scrim/50 backdrop-blur-sm lg:items-center"
      onClick={onClose}
    >
      <div
        ref={sheetRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="review-modal-title"
        tabIndex={-1}
        // The confirm button lives in a sticky footer inside this
        // scroll box (below), so it is always visible above the mobile
        // bottom nav (ADR-071 PR3) — the sheet no longer runs off-screen.
        className="flex max-h-[92dvh] w-full flex-col overflow-y-auto rounded-t-lg border-2 border-ink bg-surface focus:outline-none lg:max-w-[480px] lg:rounded-lg lg:neo-lg"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="flex items-center justify-between border-b-2 border-ink bg-surface px-6 pt-6 pb-3">
          <h2 id="review-modal-title" className="font-display text-xl font-bold uppercase tracking-tight">
            Order Review
          </h2>
          <button
            onClick={onClose}
            aria-label="Close"
            className="flex h-11 w-11 items-center justify-center rounded-md border-2 border-ink hover:bg-surface-container"
          >
            <X size={18} weight="bold" />
          </button>
        </div>

        <div className="px-6 pt-5">
        <div className="mb-5 flex flex-col gap-2.5 text-sm">
          <Row k="Product" v={game.name} />
          <Row k="Package" v={pkg.name} />
          <Row k={playerLabel} v={serverId ? `${playerId} (${serverId})` : playerId} mask />
          <Row k="Payment Channel" v={channelLabel} />
        </div>

        <hr className="mb-5 border-t-2 border-ink" />

        <div className="mb-5 flex flex-col gap-3">
          <div>
            <label htmlFor="reviewEmail" className={labelClass}>
              Email address
            </label>
            <input
              id="reviewEmail"
              type="email"
              value={customerEmail}
              onChange={(e) => setCustomerEmail(e.target.value)}
              placeholder="you@example.com"
              readOnly={emailLocked}
              aria-readonly={emailLocked}
              className={emailLocked ? `${inputClass} cursor-not-allowed opacity-70` : inputClass}
            />
            {emailLocked && (
              <p className="mt-1.5 text-xs text-outline">
                {nightMarket
                  ? "Your verified email. Your Night Market card belongs to it."
                  : "Your member email. Sign out on the Membership page to use a different address."}
              </p>
            )}
          </div>
          <div>
            <label htmlFor="reviewName" className={labelClass}>
              Full name
            </label>
            <input
              id="reviewName"
              type="text"
              value={customerName}
              onChange={(e) => setCustomerName(e.target.value)}
              placeholder="Full name"
              className={inputClass}
            />
          </div>
          <div>
            <label htmlFor="reviewPhone" className={labelClass}>
              Phone number
            </label>
            <PhoneInput
              id="reviewPhone"
              value={customerPhone}
              onChange={setCustomerPhone}
              placeholder={customerPhone.country === "MY" ? "e.g. 012-3456789" : "Phone number"}
              fieldClassName={fieldClass}
              required
            />
            <p className="mt-1.5 text-[11.5px] text-on-surface-variant">
              Required for FPX banking verification &amp; instant WhatsApp delivery receipt.
            </p>
          </div>

          <label className="flex cursor-pointer items-center gap-2 pt-1 text-[12px] text-on-surface-variant">
            <input
              type="checkbox"
              checked={rememberMe}
              onChange={(e) => setRememberMe(e.target.checked)}
              className="h-4 w-4 rounded accent-primary"
            />
            <span>Remember contact details for faster checkout</span>
          </label>
        </div>

        <hr className="mb-5 border-t-2 border-ink" />

        <div className="mb-5">
          <label htmlFor="reviewVoucher" className={labelClass}>
            Voucher Code
          </label>
          {appliedVoucher ? (
            <div className="flex items-center justify-between rounded-lg border-2 border-primary bg-primary-fixed px-3.5 py-2.5">
              <span className="text-sm font-semibold">{appliedVoucher.code}</span>
              <button type="button" onClick={handleRemoveVoucher} className="text-[13px] font-semibold text-on-surface-variant hover:text-danger">
                Remove
              </button>
            </div>
          ) : (
            <div className="flex gap-2">
              <input
                id="reviewVoucher"
                type="text"
                value={voucherCode}
                onChange={(e) => setVoucherCode(e.target.value)}
                placeholder="Enter voucher code"
                className={inputClass}
              />
              <Button onClick={handleApplyVoucher} disabled={applying || voucherCode.trim().length === 0} className="shrink-0 px-4">
                {applying ? "Checking…" : "Apply"}
              </Button>
            </div>
          )}
          {voucherError && <p className="mt-1.5 text-[12.5px] text-danger">{voucherError}</p>}
        </div>

        {nightMarket && (
          <p className="mb-5 text-[12.5px] text-on-surface-variant">Promo codes can&apos;t be used with a Night Market card.</p>
        )}

        {onPromoChange && (
          <div className="mb-5">
            {promoCode || promoOpen ? (
              <>
                <label htmlFor="reviewPromo" className={labelClass}>
                  Promo Code
                </label>
                {promoCode ? (
                  <div className="flex items-center justify-between rounded-lg border-2 border-primary bg-primary-fixed px-3.5 py-2.5">
                    <span className="text-sm font-semibold">{promoCode}</span>
                    <button type="button" onClick={handleRemovePromo} className="text-[13px] font-semibold text-on-surface-variant hover:text-danger">
                      Remove
                    </button>
                  </div>
                ) : (
                  <div className="flex gap-2">
                    <input
                      id="reviewPromo"
                      type="text"
                      value={promoInput}
                      onChange={(e) => setPromoInput(e.target.value)}
                      placeholder="Enter promo code"
                      autoCapitalize="characters"
                      className={inputClass}
                    />
                    <Button onClick={handleApplyPromo} disabled={promoInput.trim().length === 0} className="shrink-0 px-4">
                      Apply
                    </Button>
                  </div>
                )}
                {promoCode === null && promoInput === linkCode && linkCode !== "" && !contactReady && !promoHint && !promoError && (
                  <p className="mt-1.5 text-[12.5px] text-on-surface-variant">This applies once your email and phone number are in.</p>
                )}
                {promoChecking && <p className="mt-1.5 text-[12.5px] text-on-surface-variant">Checking…</p>}
                {promoCode !== null && preview === null && previewFailed && (
                  <p className="mt-1.5 text-[12.5px] text-danger">Couldn&apos;t check this code. Check your connection, then remove it and apply it again.</p>
                )}
                {promoSaved > 0 && (
                  <p className="mt-1.5 text-[12.5px] font-semibold text-primary-on-surface">You save {show(promoSaved)}</p>
                )}
                {(promoHint ?? promoError) && <p className="mt-1.5 text-[12.5px] text-danger">{promoHint ?? promoError}</p>}
                {memberPriceBeatsPromo && (
                  <p className="mt-1.5 text-[12.5px] text-on-surface-variant">
                    Your member price ({pkg.memberPrice!.display}) is lower. A promo code uses the standard price, so remove it to pay the member price.
                  </p>
                )}
              </>
            ) : (
              <button
                type="button"
                onClick={() => setPromoOpen(true)}
                className="text-[13px] font-semibold text-primary-on-surface underline underline-offset-2"
              >
                Have a promo code?
              </button>
            )}
          </div>
        )}

        <hr className="mb-5 border-t-2 border-ink" />

        <div className="mb-5 flex flex-col gap-1.5">
          {chargedAsMember && (
            <div className="flex items-center justify-between text-sm text-on-surface-variant">
              <span>Standard price</span>
              <span className="line-through">{pkg.price.display}</span>
            </div>
          )}
          {nightMarketSaved > 0 ? (
            <>
              <Row k="Package Price" v={show(packagePrice + nightMarketSaved)} />
              <div className="flex items-center justify-between text-sm text-primary-on-surface">
                <span>Night Market card</span>
                <span>{show(-nightMarketSaved)}</span>
              </div>
            </>
          ) : (
            <Row k={chargedAsMember ? "Member Price" : "Package Price"} v={show(packagePrice)} />
          )}
          {promoSaved > 0 && (
            <div className="flex items-center justify-between text-sm text-primary-on-surface">
              <span>Promo ({promoCode})</span>
              <span>{show(-promoSaved)}</span>
            </div>
          )}
          {!chargedAsMember && showMembershipUpsell && topTierMemberPriceRm !== null && (
            <div className="flex min-h-[60px] items-center justify-between gap-3 rounded-lg border-2 border-ink bg-secondary-container px-3.5 py-2 text-on-secondary-container">
              <div className="flex items-center gap-2">
                <Crown size={16} weight="fill" className="shrink-0 text-on-secondary-container/70" />
                <div>
                  <p className="text-[10px] font-bold uppercase tracking-wide text-on-secondary-container/70">
                    Members Pay
                  </p>
                  <p className="font-mono text-xl font-bold leading-tight">
                    {formatMoney(toMinor(topTierMemberPriceRm))}
                  </p>
                </div>
              </div>
              <Link
                href="/membership"
                target="_blank"
                onClick={(e) => e.stopPropagation()}
                className="flex shrink-0 items-center gap-1 text-[11.5px] font-bold underline underline-offset-2"
              >
                Become a Member
                <ArrowRight size={11} weight="bold" />
              </Link>
            </div>
          )}
          {transactionFee != null && <Row k="Transaction Fee" v={show(transactionFee)} />}
          {appliedVoucher && (
            <div className="flex items-center justify-between text-sm text-primary-on-surface">
              <span>Voucher Discount</span>
              <span>{show(-voucherDiscount)}</span>
            </div>
          )}
          <div className="flex items-center justify-between pt-1">
            <span className="text-base font-extrabold">Total</span>
            <span className="font-mono text-xl font-bold text-primary-on-surface">{show(payable)}</span>
          </div>
        </div>

        {quotaFellBackToStandard && (
          <p className="mx-6 mb-4 rounded-md border-2 border-ink bg-surface-container px-3 py-2 text-[12.5px] leading-relaxed text-on-surface-variant">
            Your member quota for this cycle is used up, so this order is at the standard price.
          </p>
        )}
        {memberPriceStopsAtQuota && (
          <p className="mx-6 mb-4 rounded-md border-2 border-ink bg-surface-container px-3 py-2 text-[12.5px] leading-relaxed text-on-surface-variant">
            Your member discount covers the first {formatMoney(toMinor(quotaRemainingRm!))} of this order, the quota you have left this cycle.
          </p>
        )}

        <label className="mb-1 flex cursor-pointer items-start gap-2.5">
          <input
            type="checkbox"
            checked={tcChecked}
            onChange={(e) => setTcChecked(e.target.checked)}
            className="mt-0.5 h-[18px] w-[18px] shrink-0 accent-primary"
          />
          <span className="text-[12.5px] leading-relaxed text-on-surface-variant">
            I agree to the{" "}
            <Link href="/terms" target="_blank" className="text-primary-on-surface underline" onClick={(e) => e.stopPropagation()}>
              Terms &amp; Conditions
            </Link>{" "}
            {loginGame
              ? "and confirm that the login details I entered are correct. A wrong login means the supplier can't complete this order."
              : "and confirm that the Player ID above is correct. Delivery to an incorrect ID cannot be reversed."}
          </span>
        </label>
        </div>

        {/* Sticky footer — the confirm CTA is always in view above the
          * mobile bottom nav, no matter how far the sheet scrolls
          * (ADR-071 PR3). */}
        <div className="sticky bottom-0 mt-4 border-t-2 border-ink bg-surface px-6 pt-4 pb-[calc(1.5rem+env(safe-area-inset-bottom))] lg:pb-6">
          {submitError && (
            <p className="mb-3 rounded-md border-2 border-danger bg-danger-container p-3 text-[13px] text-on-danger-container">
              {submitError}
            </p>
          )}
          {!tcChecked && (
            <p className="mb-2 text-center text-[12px] text-on-surface-variant">Tick the box above to continue.</p>
          )}
          <Button onClick={handleConfirmWithRemember} disabled={!canConfirm} className="w-full justify-center">
            {submitting
              ? "Processing…"
              : payable === 0
                ? "Confirm: Fully Covered by Voucher"
                : `Confirm & Pay ${show(payable)}`}
          </Button>

          <SecurePaymentNote compact className="mt-3" />
        </div>
      </div>
    </div>
  );
}

function Row({ k, v, mask }: { k: string; v: string; mask?: boolean }) {
  return (
    <div className="flex items-start justify-between gap-3">
      <span className="text-on-surface-variant">{k}</span>
      <span className="text-right font-semibold" data-clarity-mask={mask ? "true" : undefined}>{v}</span>
    </div>
  );
}
