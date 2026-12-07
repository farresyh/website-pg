import Link from "next/link";

/**
 * ADR-148: the PekanClip logo, the kit's horizontal SVG (logo kit v1.0; never redrawn in CSS).
 * Light backgrounds only; the kit's minimum is 140 px wide, which `sm` (44 px tall) just meets.
 */
export function ClipLogo({ href = "/", size = "md" }: { href?: string; size?: "md" | "sm" }) {
  return (
    <Link href={href} className="inline-flex items-center" aria-label="PekanClip">
      {/* eslint-disable-next-line @next/next/no-img-element -- a static brand SVG */}
      <img src="/images/clip/pekanclip-horizontal.svg" alt="" className={size === "sm" ? "h-11 w-auto" : "h-12 w-auto"} />
    </Link>
  );
}
