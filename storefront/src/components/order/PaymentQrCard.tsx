"use client";

import { useEffect, useState } from "react";
import { DownloadSimple, QrCode } from "@phosphor-icons/react/dist/ssr";
import Button from "@/components/ui/Button";
import { paymentQrSvg, type TrackedOrder } from "@/lib/track-order";

type PaymentQr = NonNullable<TrackedOrder["payment_qr"]>;

/** Seconds left until `expiresAt`, ticking; 0 once it has passed. */
function useSecondsLeft(expiresAt: string): number {
  const end = Date.parse(expiresAt);
  const [left, setLeft] = useState(() => Math.max(0, Math.ceil((end - Date.now()) / 1000)));
  useEffect(() => {
    const timer = setInterval(() => setLeft(Math.max(0, Math.ceil((end - Date.now()) / 1000))), 1000);
    return () => clearInterval(timer);
  }, [end]);
  return left;
}

/** The SVG the backend draws, as a blob URL for an `<img>` (fetched with the brand header). */
function useQrImage(orderNumber: string, live: boolean): string | null {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    if (!live) return;
    let objectUrl: string | null = null;
    let cancelled = false;
    paymentQrSvg(orderNumber)
      .then((svg) => {
        if (cancelled) return;
        objectUrl = URL.createObjectURL(new Blob([svg], { type: "image/svg+xml" }));
        setUrl(objectUrl);
      })
      .catch(() => {});
    return () => {
      cancelled = true;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
      setUrl(null);
    };
  }, [orderNumber, live]);
  return url;
}

/** Draws the QR onto a white canvas and downloads it as a PNG the bank app can open from the gallery. */
async function saveAsPng(svgUrl: string, fileName: string): Promise<void> {
  const image = new Image();
  image.src = svgUrl;
  await image.decode();
  const size = 720;
  const canvas = document.createElement("canvas");
  canvas.width = size;
  canvas.height = size;
  const context = canvas.getContext("2d");
  if (!context) return;
  context.fillStyle = "#ffffff";
  context.fillRect(0, 0, size, size);
  context.drawImage(image, 0, 0, size, size);
  const png = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/png"));
  if (!png) return;
  const link = document.createElement("a");
  link.href = URL.createObjectURL(png);
  link.download = fileName;
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}

/**
 * Our own QR on the order status page, for any gateway that returns one
 * (ADR-022 2026-12-14 second addendum, decisions 7–8): the amount, the QR, a
 * countdown from the server's `expires_at`, and Save QR for paying from a
 * phone's own bank app. Once the QR has ended while the order is still
 * Pending, it says so and warns against paying twice.
 */
export default function PaymentQrCard({ orderNumber, qr, tryAgainHref }: { orderNumber: string; qr: PaymentQr; tryAgainHref: string | null }) {
  const secondsLeft = useSecondsLeft(qr.expires_at);
  const live = qr.payload !== null && secondsLeft > 0;
  const imageUrl = useQrImage(orderNumber, live);
  const amount = qr.amount.display;
  const method = qr.method ?? "your bank app";

  if (!live) {
    return (
      <div className="flex flex-col gap-3 rounded-lg border-2 border-ink bg-surface-container-lowest p-6 neo">
        <p className="font-display text-headline-sm">QR expired</p>
        <p className="text-[13px] leading-relaxed text-on-surface-variant">
          This QR can no longer be paid. <strong className="text-on-surface">Paid just before it expired?</strong> Don&apos;t pay again:
          your payment is matched to order {orderNumber}, and this page turns to Paid within a few minutes.
        </p>
        {tryAgainHref && (
          <Button href={tryAgainHref} variant="outline" className="justify-center self-start">
            Get a new QR
          </Button>
        )}
      </div>
    );
  }

  const clock = `${Math.floor(secondsLeft / 60)}:${String(secondsLeft % 60).padStart(2, "0")}`;

  return (
    <div className="flex flex-col gap-4 rounded-lg border-2 border-ink bg-surface-container-lowest p-6 neo">
      <div className="flex items-center justify-between gap-3">
        <p className="flex items-center gap-2 font-display text-headline-sm">
          <QrCode size={20} weight="fill" aria-hidden="true" /> Scan to pay · {method}
        </p>
        <p className="font-mono text-headline-sm font-bold text-primary-on-surface">{amount}</p>
      </div>

      <div className="flex flex-col items-center gap-3">
        <div className="flex h-64 w-64 items-center justify-center rounded-md border-2 border-ink bg-white p-2">
          {imageUrl ? (
            // eslint-disable-next-line @next/next/no-img-element -- a blob URL from our own API, not an optimisable asset
            <img src={imageUrl} alt={`${method} QR code for ${amount}, order ${orderNumber}`} className="h-full w-full" />
          ) : (
            <span className="text-[13px] text-on-surface-variant">Loading QR…</span>
          )}
        </div>
        <p className="text-[13px] text-on-surface-variant">
          QR expires in <span className="font-mono font-bold text-on-surface" aria-hidden="true">{clock}</span>
          <span className="sr-only">{Math.ceil(secondsLeft / 60)} minutes</span>
        </p>
        {imageUrl && (
          <Button onClick={() => void saveAsPng(imageUrl, `${orderNumber}-qr.png`)} className="justify-center">
            <DownloadSimple size={16} weight="bold" aria-hidden="true" /> Save QR to photos
          </Button>
        )}
      </div>

      <ol className="flex list-decimal flex-col gap-1.5 pl-5 text-[13px] leading-relaxed text-on-surface-variant">
        <li>On a phone, tap Save QR to photos (or press and hold the QR to save it).</li>
        <li>Open your bank app, choose Scan, and pick the QR from your gallery.</li>
        <li>
          Pay <strong className="text-on-surface">{amount}</strong>, then come back here. This page updates by itself.
        </li>
      </ol>
      <p className="text-[12px] text-on-surface-variant">On a computer? Scan the QR straight from this screen with your phone&apos;s bank app.</p>
    </div>
  );
}
