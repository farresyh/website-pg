import Image from "next/image";
import { Bank, Wallet } from "@phosphor-icons/react/dist/ssr";

/**
 * Real, brand-official payment marks for the checkout / membership
 * payment-method pickers, homepage and footer (`public/images/payments/`).
 * FPX and DuitNow QR are PayNet's own artwork; Touch 'n Go's is the current
 * mark from TNG Digital's own site (tngdigital.com.my, 2026-12-05); GrabPay's
 * is its green mark cut from CHIP's old e-wallet lockup (2026-12-11); Boost's
 * is its app icon as published by Boost on Google Play (2026-12-11, the same
 * mark Curlec's checkout shows). Cards fall back to a category lockup; an
 * e-wallet with no mark of its own gets a neutral glyph, never a
 * processor's artwork (the old lockup said "Pay with CHIP").
 */
type Mark = { src: string; width: number; height: number; alt: string };

const MARKS: Record<"fpx" | "duitnow" | "card" | "tng" | "grab" | "boost", Mark> = {
  fpx: { src: "/images/payments/fpx.png", width: 1300, height: 710, alt: "FPX: Pay with Online Banking" },
  duitnow: { src: "/images/payments/duitnow-qr.svg", width: 165, height: 173, alt: "DuitNow QR" },
  card: { src: "/images/payments/cards.svg", width: 671, height: 113, alt: "Debit & credit card" },
  tng: { src: "/images/payments/tng.webp", width: 240, height: 240, alt: "Touch 'n Go eWallet" },
  grab: { src: "/images/payments/grabpay.svg", width: 94, height: 84, alt: "GrabPay" },
  boost: { src: "/images/payments/boost.png", width: 240, height: 240, alt: "Boost" },
};

function resolveMark(code: string, cat: string): Mark | null {
  if (code.includes("fpx") || cat === "fpx") return MARKS.fpx;
  if (code.includes("duitnow") || cat.includes("duitnow") || cat === "dnqr") return MARKS.duitnow;
  if (code.includes("card") || cat === "card") return MARKS.card;
  // Touch 'n Go's channel code is neutral (`tng_a`, ADR-022 2026-12-04 addendum, decision 20).
  if (code.startsWith("tng") || code.includes("touchngo")) return MARKS.tng;
  if (code.startsWith("grab")) return MARKS.grab;
  if (code.startsWith("boost")) return MARKS.boost;
  return null;
}

export function PaymentChannelIcon({
  channelCode,
  category,
  className = "h-5 w-auto",
}: {
  channelCode?: string;
  category?: string;
  className?: string;
}) {
  const mark = resolveMark((channelCode ?? "").toLowerCase(), (category ?? "").toLowerCase());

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
  if ((category ?? "").toLowerCase() === "ewallet") {
    return <Wallet size={20} className="text-secondary" weight="fill" />;
  }
  return <Bank size={20} className="text-primary-on-surface" weight="fill" />;
}
