import Image from "next/image";
import { Bank, Wallet } from "@phosphor-icons/react/dist/ssr";

/**
 * Real, brand-official payment marks for the checkout / membership
 * payment-method pickers, homepage and footer (`public/images/payments/`).
 * FPX and DuitNow QR are PayNet's own artwork; Touch 'n Go's is the current
 * mark from TNG Digital's own site (tngdigital.com.my, 2026-12-05); GrabPay's
 * is its green mark cut from CHIP's old e-wallet lockup (2026-12-11); Boost's
 * is its app icon as published by Boost on Google Play (2026-12-11, the same
 * mark Curlec's checkout shows). GCash's is the mark in gcash.com's own header
 * (2026-12-18). PayNow's wordmark and QR Ph's logo were supplied by the
 * founder (2026-12-18): neither ABS nor BSP publishes a logo file. Cards fall
 * back to a category lockup; an
 * e-wallet with no mark of its own gets a neutral glyph, never a
 * processor's artwork (the old lockup said "Pay with CHIP").
 */
/** `named`: a wordmark that already reads as the method's name, so no label goes beside it. */
type Mark = { src: string; width: number; height: number; alt: string; named?: boolean };

const MARKS: Record<"fpx" | "duitnow" | "card" | "tng" | "grab" | "boost" | "paynow" | "qrph" | "gcash", Mark> = {
  fpx: { src: "/images/payments/fpx.png", width: 1300, height: 710, alt: "FPX: Pay with Online Banking" },
  duitnow: { src: "/images/payments/duitnow-qr.svg", width: 165, height: 173, alt: "DuitNow QR" },
  card: { src: "/images/payments/cards.svg", width: 671, height: 113, alt: "Debit & credit card" },
  tng: { src: "/images/payments/tng.webp", width: 240, height: 240, alt: "Touch 'n Go eWallet" },
  grab: { src: "/images/payments/grabpay.svg", width: 94, height: 84, alt: "GrabPay" },
  boost: { src: "/images/payments/boost.png", width: 240, height: 240, alt: "Boost" },
  paynow: { src: "/images/payments/paynow.png", width: 2000, height: 382, alt: "PayNow", named: true },
  qrph: { src: "/images/payments/qrph.svg", width: 3000, height: 710, alt: "QR Ph", named: true },
  gcash: { src: "/images/payments/gcash.svg", width: 72, height: 61, alt: "GCash" },
};

/**
 * The mark for a method, by its `method_key` from the catalog (ADR-022
 * 2026-12-11 PayLater addendum, decision 11), never guessed from the channel
 * code. FPX, DuitNow QR and cards also match by category, as every FPX row
 * shares PayNet's mark. A method with no official mark yet (Grab PayLater
 * until HitPay's display terms) gets the neutral glyph below.
 */
const MARK_BY_METHOD: Record<string, Mark> = {
  tng: MARKS.tng,
  grabpay: MARKS.grab,
  boost: MARKS.boost,
  paynow: MARKS.paynow,
  qrph: MARKS.qrph,
  gcash: MARKS.gcash,
};
const MARK_BY_CATEGORY: Record<string, Mark> = {
  fpx: MARKS.fpx,
  duitnow_qr: MARKS.duitnow,
  card: MARKS.card,
};

function markFor(methodKey?: string | null, category?: string): Mark | null {
  return MARK_BY_METHOD[methodKey ?? ""] ?? MARK_BY_CATEGORY[category ?? ""] ?? null;
}

/** Whether a method's mark already spells its name (a wordmark), so a label beside it would repeat it. */
export function markShowsName(methodKey?: string | null, category?: string): boolean {
  return markFor(methodKey, category)?.named === true;
}

export function PaymentChannelIcon({
  methodKey,
  category,
  className = "h-5 w-auto",
}: {
  methodKey?: string | null;
  category?: string;
  className?: string;
}) {
  const mark = markFor(methodKey, category);

  if (mark) {
    return (
      <Image
        src={mark.src}
        alt={mark.alt}
        width={mark.width}
        height={mark.height}
        className={`${className} max-w-[140px] object-contain`}
      />
    );
  }

  // Unknown method — a neutral glyph, never a fabricated brand mark.
  if (category === "ewallet" || category === "paylater") {
    return <Wallet size={20} className="text-secondary" weight="fill" />;
  }
  return <Bank size={20} className="text-primary-on-surface" weight="fill" />;
}
