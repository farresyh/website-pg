"use client";

import type { JokiSelection } from "@/lib/joki";
import { useEffect, useRef, useState } from "react";
import RegionLink, { useRegion } from "@/components/RegionLink";
import { X } from "@phosphor-icons/react/dist/ssr";
import PhoneInput from "@/components/ui/PhoneInput";
import type { Phone } from "@/lib/phone";
import PromoField from "@/components/order/PromoField";
import ReviewFooter from "@/components/order/ReviewFooter";
import ReviewRow from "@/components/order/ReviewRow";
import ReviewTotals from "@/components/order/ReviewTotals";
import VoucherField, { type AppliedVoucher } from "@/components/order/VoucherField";
import { fieldClass, inputClass, labelClass } from "@/components/order/review-styles";
import { previewVoucher } from "@/lib/vouchers";
import type { CheckoutTotalPreview } from "@/lib/checkout";
import type { Game, GamePackage } from "@/lib/catalog";
import { formatIn, type Money } from "@/lib/money";
import { reviewTotals } from "@/lib/review-totals";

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
  topTierMemberPrice?: Money | null;
  /** 2026-09-20 quota transparency: true once we know this visitor is a signed-in member (any tier). */
  isMember?: boolean;
  /** The member's remaining monthly quota, RM — says before "Confirm & Pay" where a partial member discount stops. */
  quotaRemaining?: Money | null;
  /** ADR-126: a joki order's climb — the voucher preview prices it like checkout. */
  joki?: JokiSelection;
  /** ADR-118: the applied KOL promo code (OrderForm's totals preview validates it), its refusal, and the setter. Omitted on the joki form: no promo there (V2). */
  promoCode?: string | null;
  /** The totals preview for the current inputs failed (network, timeout), so a promo can't be confirmed yet. */
  previewFailed: boolean;
  promoError?: string | null;
  onPromoChange?: (code: string | null) => void;
  /** The player account the promo's new-customer rule checks, also sent with a voucher preview. */
  promoPlayerId?: string;
  promoServerId?: string;
  /** ADR-141: paying with a Night Market card (the price row shows the card's saving; no promo field). */
  nightMarket?: boolean;
}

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
  topTierMemberPrice = null,
  isMember = false,
  quotaRemaining = null,
  joki,
  promoCode = null,
  previewFailed,
  promoError = null,
  onPromoChange,
  promoPlayerId = "",
  promoServerId = "",
  nightMarket = false,
}: ReviewModalProps) {
  const region = useRegion();
  const [tcChecked, setTcChecked] = useState(false);
  const [rememberMe, setRememberMe] = useState(true);

  const [appliedVoucher, setAppliedVoucher] = useState<AppliedVoucher | null>(null);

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

  if (!open) return null;

  const contactFilled =
    customerEmail.trim().length > 0 &&
    customerName.trim().length > 0 &&
    customerPhone.number.trim().length > 0;

  function handleVoucherChange(voucher: AppliedVoucher | null) {
    setAppliedVoucher(voucher);
    onVoucherChange(voucher?.code ?? null);
  }

  const totals = reviewTotals({
    pkg,
    preview,
    voucherDiscountMinor: appliedVoucher?.result.discount_money.minor ?? 0,
    promoCode,
    nightMarket,
    isMember,
    quotaRemaining,
  });
  const show = (minor: number) => formatIn(totals.currency, minor);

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
          <ReviewRow k="Product" v={game.name} />
          <ReviewRow k="Package" v={pkg.name} />
          <ReviewRow k={playerLabel} v={serverId ? `${playerId} (${serverId})` : playerId} mask />
          <ReviewRow k="Payment Channel" v={channelLabel} />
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
              {region.code === "MY"
                ? "Required for FPX banking verification & instant WhatsApp delivery receipt."
                : "Required for your payment & instant WhatsApp delivery receipt."}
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

        <VoucherField
          applied={appliedVoucher}
          emailEntered={customerEmail.trim().length > 0}
          promoAvailable={onPromoChange !== undefined}
          onCheck={(code) =>
            previewVoucher(
              game.id,
              pkg.id,
              code,
              customerEmail,
              customerPhone,
              joki,
              promoCode ? { code: promoCode, playerId: promoPlayerId, serverId: promoServerId } : undefined,
            )
          }
          onChange={handleVoucherChange}
        />

        {nightMarket && (
          <p className="mb-5 text-[12.5px] text-on-surface-variant">Promo codes can&apos;t be used with a Night Market card.</p>
        )}

        {onPromoChange && (
          <PromoField
            code={promoCode}
            error={promoError}
            onChange={onPromoChange}
            customerEmail={customerEmail}
            customerPhone={customerPhone}
            // A member's price beats a promo (ADR-118 decision 4), and a voucher
            // already applied was quoted without one.
            mayAutoApply={!isMember && appliedVoucher === null}
            quoted={preview !== null}
            quoteFailed={previewFailed}
            saved={totals.promoSaved > 0 ? show(totals.promoSaved) : null}
            lowerMemberPrice={totals.memberPriceBeatsPromo && pkg.memberPrice ? pkg.memberPrice.display : null}
          />
        )}

        <hr className="mb-5 border-t-2 border-ink" />

        <ReviewTotals
          totals={totals}
          standardPrice={pkg.price}
          total={preview ? show(totals.payable) : previewFailed ? `${show(totals.payable)} + fee` : "…"}
          promoCode={promoCode}
          voucherApplied={appliedVoucher !== null}
          upsellPrice={showMembershipUpsell ? topTierMemberPrice : null}
          quotaRemaining={quotaRemaining}
        />

        <label className="mb-1 flex cursor-pointer items-start gap-2.5">
          <input
            type="checkbox"
            checked={tcChecked}
            onChange={(e) => setTcChecked(e.target.checked)}
            className="mt-0.5 h-[18px] w-[18px] shrink-0 accent-primary"
          />
          <span className="text-[12.5px] leading-relaxed text-on-surface-variant">
            I agree to the{" "}
            <RegionLink href="/terms" target="_blank" className="text-primary-on-surface underline" onClick={(e) => e.stopPropagation()}>
              Terms &amp; Conditions
            </RegionLink>{" "}
            {loginGame
              ? "and confirm that the login details I entered are correct. A wrong login means the supplier can't complete this order."
              : "and confirm that the Player ID above is correct. Delivery to an incorrect ID cannot be reversed."}
          </span>
        </label>
        </div>

        <ReviewFooter
          total={preview ? show(totals.payable) : null}
          free={preview !== null && totals.payable === 0}
          totalFailed={previewFailed}
          termsAccepted={tcChecked}
          contactFilled={contactFilled}
          submitting={submitting}
          submitError={submitError}
          onConfirm={handleConfirmWithRemember}
        />
      </div>
    </div>
  );
}
