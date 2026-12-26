import { useState } from "react";
import Button from "@/components/ui/Button";
import { inputClass, labelClass } from "@/components/order/review-styles";
import { ApiError } from "@/lib/api-client";
import type { VoucherPreviewResult } from "@/lib/vouchers";

export interface AppliedVoucher {
  code: string;
  result: VoucherPreviewResult;
}

/**
 * The review modal's voucher (ADR-024): type a code, Apply checks it against
 * this order, Remove takes it off. The applied voucher lives in the modal,
 * because the price breakdown and the promo field read it too.
 */
export default function VoucherField({
  applied,
  emailEntered,
  promoAvailable,
  onCheck,
  onChange,
}: {
  applied: AppliedVoucher | null;
  /** A voucher belongs to an email address, so it can't be checked without one. */
  emailEntered: boolean;
  /** There is a promo field below that a refused code may belong in. */
  promoAvailable: boolean;
  /** Reads only: the credit is spent by the checkout itself. */
  onCheck: (code: string) => Promise<VoucherPreviewResult>;
  onChange: (voucher: AppliedVoucher | null) => void;
}) {
  const [input, setInput] = useState("");
  const [checking, setChecking] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function handleApply() {
    const code = input.trim();
    if (code.length === 0) return;
    if (!emailEntered) {
      setError("Enter your email address above first.");
      return;
    }

    setChecking(true);
    setError(null);
    try {
      onChange({ code, result: await onCheck(code) });
    } catch (err) {
      onChange(null);
      // ADR-118 V17: every voucher starts with VC-; anything else is likely a promo code.
      setError(
        promoAvailable && !/^vc-/i.test(code)
          ? "That isn't a voucher code. If it's a promo code, enter it under Promo Code below."
          : err instanceof ApiError
            ? err.message
            : "Couldn't check that voucher. Please try again.",
      );
    } finally {
      setChecking(false);
    }
  }

  function handleRemove() {
    setInput("");
    setError(null);
    onChange(null);
  }

  return (
    <div className="mb-5">
      <label htmlFor="reviewVoucher" className={labelClass}>
        Voucher Code
      </label>
      {applied ? (
        <div className="flex items-center justify-between rounded-lg border-2 border-primary bg-primary-fixed px-3.5 py-2.5">
          <span className="text-sm font-semibold">{applied.code}</span>
          <button type="button" onClick={handleRemove} className="text-[13px] font-semibold text-on-surface-variant hover:text-danger">
            Remove
          </button>
        </div>
      ) : (
        <div className="flex gap-2">
          <input
            id="reviewVoucher"
            type="text"
            value={input}
            onChange={(e) => setInput(e.target.value)}
            placeholder="Enter voucher code"
            className={inputClass}
          />
          <Button onClick={handleApply} disabled={checking || input.trim().length === 0} className="shrink-0 px-4">
            {checking ? "Checking…" : "Apply"}
          </Button>
        </div>
      )}
      {error && <p className="mt-1.5 text-[12.5px] text-danger">{error}</p>}
    </div>
  );
}
