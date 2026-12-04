import Link from "next/link";

/** ADR-148: the PekanClip wordmark (a proposal in the design; "Clip" in cyan). */
export function ClipLogo({ href = "/", size = "md" }: { href?: string; size?: "md" | "sm" }) {
  return (
    <Link href={href} className="inline-flex items-center gap-2" aria-label="PekanClip">
      <span aria-hidden className={`grid place-items-center rounded-[6px] border-2 border-pc-ink bg-pc-primary font-pc-display font-bold text-pc-on-primary shadow-pc-2 ${size === "sm" ? "size-7 text-xs" : "size-9 text-sm"}`}>
        PC
      </span>
      <span className={`font-pc-display font-bold tracking-[-0.02em] ${size === "sm" ? "text-lg" : "text-2xl"}`}>
        <span className="text-pc-ink">Pekan</span>
        <span className="text-pc-teal">Clip</span>
      </span>
    </Link>
  );
}
