import Button from "@/components/ui/Button";
import { SecurePaymentNote } from "@/components/payment/PaymentMarks";

/**
 * The review modal's sticky footer: always in view above the mobile bottom
 * nav, no matter how far the sheet scrolls (ADR-071 PR3).
 *
 * The button names an amount only when it is the server's own total, and waits
 * for it: the package price alone leaves out the transaction fee. A total that
 * failed to load opens the button without an amount, so nobody is stuck; the
 * charge is priced server-side either way (ORD-9).
 */
export default function ReviewFooter({
  total,
  free,
  totalFailed,
  termsAccepted,
  contactFilled,
  submitting,
  submitError,
  onConfirm,
}: {
  /** The server's total, formatted; null while it loads or after it failed. */
  total: string | null;
  /** A voucher covers all of it. */
  free: boolean;
  totalFailed: boolean;
  termsAccepted: boolean;
  contactFilled: boolean;
  submitting: boolean;
  submitError: string | null;
  onConfirm: () => void;
}) {
  const totalReady = total !== null || totalFailed;

  function label() {
    if (submitting) return "Processing…";
    if (!totalReady) return "Calculating total…";
    if (free) return "Confirm: Fully Covered by Voucher";
    return total === null ? "Confirm & Pay" : `Confirm & Pay ${total}`;
  }

  return (
    <div className="sticky bottom-0 mt-4 border-t-2 border-ink bg-surface px-6 pt-4 pb-[calc(1.5rem+env(safe-area-inset-bottom))] lg:pb-6">
      {submitError && (
        <p className="mb-3 rounded-md border-2 border-danger bg-danger-container p-3 text-[13px] text-on-danger-container">
          {submitError}
        </p>
      )}
      {!termsAccepted && (
        <p className="mb-2 text-center text-[12px] text-on-surface-variant">Tick the box above to continue.</p>
      )}
      {total === null && totalFailed && (
        <p className="mb-2 text-center text-[12px] text-on-surface-variant">
          We couldn&apos;t load the total with the transaction fee. The payment page shows the exact amount.
        </p>
      )}
      <Button onClick={onConfirm} disabled={!termsAccepted || !contactFilled || !totalReady || submitting} className="w-full justify-center">
        {label()}
      </Button>

      <SecurePaymentNote compact className="mt-3" />
    </div>
  );
}
