import { useEffect, useRef, useState } from "react";
import Button from "@/components/ui/Button";
import { inputClass, labelClass } from "@/components/order/review-styles";
import { isPossiblePhone, type Phone } from "@/lib/phone";
import { rememberedPromoCode } from "@/lib/promo";

/**
 * The review modal's KOL promo code (ADR-118). Only the server judges a code:
 * `onChange` sends it into the totals preview, which prices it or refuses it.
 *
 * 2026-11-07 addendum: a KOL link's code is prefilled, then applied once the
 * contact details are in, because the server's new-customer rule needs them.
 * Paying without it was too easy: the pay button stays on screen with the full
 * price while the field sits below it on a phone. A code the customer types
 * still takes Apply.
 */
export default function PromoField({
  code,
  error,
  onChange,
  customerEmail,
  customerPhone,
  mayAutoApply,
  quoted,
  quoteFailed,
  saved,
  lowerMemberPrice,
}: {
  /** The code on this order, or null. */
  code: string | null;
  /** Why the server refused the last one. */
  error: string | null;
  onChange: (code: string | null) => void;
  customerEmail: string;
  customerPhone: Phone;
  /** False when the link's code must stay the customer's own choice. */
  mayAutoApply: boolean;
  /** The server's total for the current inputs is in, or it failed. */
  quoted: boolean;
  quoteFailed: boolean;
  /** What the code saves, formatted; null when nothing. */
  saved: string | null;
  /** The member's own price, formatted, when it is lower than with the code. */
  lowerMemberPrice: string | null;
}) {
  const [linkCode] = useState(() => rememberedPromoCode() ?? "");
  const [input, setInput] = useState(linkCode);
  const [open, setOpen] = useState(() => linkCode.length > 0);
  const [hint, setHint] = useState<string | null>(null);
  const autoTriedFor = useRef<string | null>(null);

  const contactReady = /^\S+@\S+\.\S+$/.test(customerEmail.trim()) && isPossiblePhone(customerPhone);
  const linkCodeWaiting = linkCode !== "" && input === linkCode && code === null;
  const autoApply = linkCodeWaiting && contactReady && mayAutoApply;
  useEffect(() => {
    if (!autoApply) return;
    // Once per email and phone: a refusal must not retry forever, but a
    // corrected phone number gets its own try. Waits out the last keystroke.
    const contactKey = `${customerEmail.trim()}|${customerPhone.country}|${customerPhone.number.trim()}`;
    if (autoTriedFor.current === contactKey) return;
    const timer = setTimeout(() => {
      autoTriedFor.current = contactKey;
      onChange(linkCode);
    }, 500);
    return () => clearTimeout(timer);
  }, [autoApply, customerEmail, customerPhone, linkCode, onChange]);

  function handleApply() {
    const typed = input.trim().toUpperCase();
    if (typed.length === 0) return;
    if (/^vc-/i.test(typed)) {
      setHint("That's a voucher code. Enter it under Voucher Code above.");
      return;
    }
    if (customerEmail.trim().length === 0 || customerPhone.number.trim().length === 0) {
      setHint("Enter your email address and phone number above first.");
      return;
    }
    setHint(null);
    onChange(typed);
  }

  function handleRemove() {
    setInput("");
    setHint(null);
    onChange(null);
  }

  if (!code && !open) {
    return (
      <div className="mb-5">
        <button
          type="button"
          onClick={() => setOpen(true)}
          className="text-[13px] font-semibold text-primary-on-surface underline underline-offset-2"
        >
          Have a promo code?
        </button>
      </div>
    );
  }

  return (
    <div className="mb-5">
      <label htmlFor="reviewPromo" className={labelClass}>
        Promo Code
      </label>
      {code ? (
        <div className="flex items-center justify-between rounded-lg border-2 border-primary bg-primary-fixed px-3.5 py-2.5">
          <span className="text-sm font-semibold">{code}</span>
          <button type="button" onClick={handleRemove} className="text-[13px] font-semibold text-on-surface-variant hover:text-danger">
            Remove
          </button>
        </div>
      ) : (
        <div className="flex gap-2">
          <input
            id="reviewPromo"
            type="text"
            value={input}
            onChange={(e) => setInput(e.target.value)}
            placeholder="Enter promo code"
            autoCapitalize="characters"
            className={inputClass}
          />
          <Button onClick={handleApply} disabled={input.trim().length === 0} className="shrink-0 px-4">
            Apply
          </Button>
        </div>
      )}
      {linkCodeWaiting && !contactReady && !hint && !error && (
        <p className="mt-1.5 text-[12.5px] text-on-surface-variant">This applies once your email and phone number are in.</p>
      )}
      {code !== null && !quoted && !quoteFailed && <p className="mt-1.5 text-[12.5px] text-on-surface-variant">Checking…</p>}
      {code !== null && !quoted && quoteFailed && (
        <p className="mt-1.5 text-[12.5px] text-danger">Couldn&apos;t check this code. Check your connection, then remove it and apply it again.</p>
      )}
      {saved !== null && <p className="mt-1.5 text-[12.5px] font-semibold text-primary-on-surface">You save {saved}</p>}
      {(hint ?? error) && <p className="mt-1.5 text-[12.5px] text-danger">{hint ?? error}</p>}
      {lowerMemberPrice !== null && (
        <p className="mt-1.5 text-[12.5px] text-on-surface-variant">
          Your member price ({lowerMemberPrice}) is lower. A promo code uses the standard price, so remove it to pay the member price.
        </p>
      )}
    </div>
  );
}
