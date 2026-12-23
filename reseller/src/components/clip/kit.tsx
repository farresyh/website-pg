import Link from "next/link";
import { rm } from "@/lib/clip/money";
import { phoneCountries, type Phone } from "@/lib/phone";

/**
 * ADR-148 F1, G10: PekanClip's own small kit on the storefront brand ("Ink-Stamped Arcade
 * Ledger"): 2px ink borders, hard offset shadows with no blur, radius 6 on controls and 8 on
 * cards, Space Grotesk headings, Inter body and uppercase buttons, JetBrains Mono numbers. Native
 * elements first; no PrimeReact under `app/clip` or `components/clip` (F1).
 *
 * One filled violet (primary) button per viewport; everything else is outline or text.
 *
 * Visual refine (founder, 2026-12-04): hard shadows only on the primary CTA and on cards marked
 * `raised` (the one card a section is about); ordinary cards take a light border, and lists use
 * dividers. Fewer uppercase labels; the rate badge is ink, not magenta.
 */

const BUTTON = {
  primary: "bg-pc-primary text-pc-on-primary border-pc-ink shadow-pc-4 hover:bg-pc-hover",
  outline: "bg-pc-card text-pc-ink border-pc-ink hover:bg-pc-low",
  danger: "bg-pc-danger text-pc-on-primary border-pc-ink shadow-pc-2",
  text: "bg-transparent text-pc-primary border-transparent hover:underline",
} as const;

export type ButtonVariant = keyof typeof BUTTON;

export function buttonClass(variant: ButtonVariant = "outline", extra = ""): string {
  return `inline-flex min-h-11 items-center justify-center gap-2 rounded-[6px] border-2 px-5 font-pc-body text-sm font-semibold transition-[transform,background-color] active:translate-x-px active:translate-y-px disabled:cursor-not-allowed disabled:border-pc-outline-variant disabled:bg-pc-high disabled:text-pc-muted disabled:shadow-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pc-cyan ${BUTTON[variant]} ${extra}`;
}

export function Button({ variant = "outline", className = "", ...props }: React.ButtonHTMLAttributes<HTMLButtonElement> & { variant?: ButtonVariant }) {
  return <button type="button" {...props} className={buttonClass(variant, className)} />;
}

export function ButtonLink({ variant = "outline", className = "", ...props }: React.ComponentProps<typeof Link> & { variant?: ButtonVariant }) {
  return <Link {...props} className={buttonClass(variant, className)} />;
}

/** "Continue with Google" on sign-up and sign-in, with Google's own coloured G. */
export function GoogleButton({ label, onClick }: { label: string; onClick: () => void }) {
  return (
    <Button onClick={onClick} className="w-full">
      {/* eslint-disable-next-line @next/next/no-img-element -- a static brand SVG */}
      <img aria-hidden alt="" src="/images/clip/google.svg" className="size-5" />
      {label}
    </Button>
  );
}

export function Card({
  children,
  className = "",
  as: Tag = "section",
  raised = false,
}: {
  children: React.ReactNode;
  className?: string;
  as?: "section" | "div" | "li" | "article";
  /** The one card a section is about: ink border and a hard shadow. Others stay light. */
  raised?: boolean;
}) {
  const edge = raised ? "border-2 border-pc-ink shadow-pc-4" : "border border-pc-outline-variant";
  return <Tag className={`rounded-[8px] bg-pc-card ${edge} ${className}`}>{children}</Tag>;
}

export function Eyebrow({ children, className = "" }: { children: React.ReactNode; className?: string }) {
  return <p className={`font-pc-body text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted ${className}`}>{children}</p>;
}

export function PageTitle({ title, lead, action }: { title: string; lead?: string; action?: React.ReactNode }) {
  return (
    <div className="flex flex-wrap items-end justify-between gap-4">
      <div className="min-w-0">
        <h1 className="font-pc-display text-[28px] font-bold leading-tight tracking-[-0.02em] text-pc-ink md:text-[40px]">{title}</h1>
        {lead && <p className="mt-2 font-pc-body text-base text-pc-muted">{lead}</p>}
      </div>
      {action}
    </div>
  );
}

export function SectionTitle({ title, action }: { title: string; action?: React.ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3">
      <h2 className="font-pc-display text-xl font-semibold text-pc-ink md:text-[22px]">{title}</h2>
      {action}
    </div>
  );
}

export { rm, rmShort } from "@/lib/clip/money";

export function views(n: number | null | undefined): string {
  return n === null || n === undefined ? "—" : n.toLocaleString("en-MY");
}

export function Mono({ children, className = "" }: { children: React.ReactNode; className?: string }) {
  return <span className={`font-pc-mono tabular-nums ${className}`}>{children}</span>;
}

const BADGE = {
  counting: "bg-pc-cyan text-pc-on-cyan border-pc-ink",
  in_review: "bg-pc-container text-pc-ink border-pc-ink border-dashed",
  held: "bg-pc-warning text-pc-ink border-pc-ink",
  final: "bg-pc-card text-pc-success border-pc-success",
  rejected: "bg-pc-danger-container text-pc-danger border-pc-danger",
  unavailable: "bg-pc-high text-pc-muted border-pc-outline",
  ready: "bg-pc-success text-pc-on-primary border-pc-ink",
  in_payout: "bg-pc-fixed text-pc-on-fixed border-pc-ink",
  paid: "bg-pc-ink text-pc-page border-pc-ink",
  open: "bg-pc-card text-pc-ink border-pc-ink",
  almost_full: "bg-pc-warning text-pc-ink border-pc-ink",
  budget_full: "bg-pc-high text-pc-muted border-pc-outline",
  closed: "bg-pc-high text-pc-muted border-pc-outline",
} as const;

export type BadgeKind = keyof typeof BADGE;

/** A status is always a word; colour never carries the meaning alone. */
export function Badge({ kind, children }: { kind: BadgeKind; children: React.ReactNode }) {
  return (
    <span className={`inline-flex h-6 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-[4px] border px-2 font-pc-body text-[11px] font-semibold uppercase tracking-[0.06em] ${BADGE[kind]}`}>
      {kind === "open" && <span aria-hidden className="size-1.5 rounded-full bg-pc-success" />}
      {kind === "final" && <span aria-hidden>✓</span>}
      {kind === "rejected" && <span aria-hidden>✕</span>}
      {children}
    </span>
  );
}

/** The rate badge: ink with white text (founder, 2026-12-04; was magenta). */
export function RateBadge({ sen, per }: { sen: number; per: string }) {
  return (
    <span className="inline-flex h-7 shrink-0 items-center gap-1 whitespace-nowrap rounded-[4px] bg-pc-ink px-2 font-pc-mono text-[13px] font-bold text-pc-page">
      {rm(sen)}
      <span className="text-[11px] font-normal">/ {per}</span>
    </span>
  );
}

export function PlatformChip({ platform }: { platform: string }) {
  const label = platform === "youtube" ? "Shorts" : "TikTok";
  return (
    <span className="inline-flex h-6 items-center gap-1.5 rounded-[4px] border-2 border-pc-ink bg-pc-card px-1.5 font-pc-body text-xs font-semibold text-pc-ink">
      {/* eslint-disable-next-line @next/next/no-img-element -- a static brand SVG */}
      <img aria-hidden alt="" src={`/images/clip/platform-${platform === "youtube" ? "youtube-shorts" : "tiktok"}.svg`} className="size-3.5" />
      {label}
    </span>
  );
}

/** "My clips" in the nav (handoff v2.1 glyph; PrimeIcons has no clapper board). Lucide's clapperboard, ISC. */
export function ClapperIcon({ className }: { className?: string }) {
  return (
    <svg aria-hidden viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" className={className}>
      <path d="M20.2 6 3 11l-.9-2.4c-.3-1.1.3-2.2 1.3-2.5l13.5-4c1.1-.3 2.2.3 2.5 1.3Z" />
      <path d="m6.2 5.3 3.1 3.9" />
      <path d="m12.4 3.4 3.1 4" />
      <path d="M3 11h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z" />
    </svg>
  );
}

/** The budget bar reads like a video timeline (design system intro). */
export function BudgetBar({ usedPercent, leftSen, usedLabel, leftLabel }: { usedPercent: number; leftSen: number; usedLabel: string; leftLabel: string }) {
  const pct = Math.max(0, Math.min(100, usedPercent));
  return (
    <div className="min-w-0">
      <div className="h-3 overflow-hidden rounded-[4px] border-2 border-pc-ink bg-pc-container" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}>
        <div className="h-full border-r-2 border-pc-ink bg-pc-cyan" style={{ width: `${pct}%` }} />
      </div>
      <div className="mt-1 flex justify-between gap-2 font-pc-mono text-[11px] text-pc-muted">
        <span>
          {pct}% {usedLabel}
        </span>
        <span className="text-pc-ink">
          {rm(leftSen)} {leftLabel}
        </span>
      </div>
    </div>
  );
}

/** A metric; `featured` is the one figure a page is about (Ready for payout on Overview). */
export function MetricTile({ label, value, hint, tone, featured = false }: { label: string; value: string; hint?: string; tone?: "danger"; featured?: boolean }) {
  if (featured) {
    return (
      <div className="rounded-[8px] border-2 border-pc-ink bg-pc-primary p-5 text-pc-on-primary shadow-pc-4">
        <p className="font-pc-body text-xs font-semibold uppercase tracking-[0.08em] opacity-80">{label}</p>
        <p className={`mt-2 font-pc-mono text-[32px] font-bold leading-none md:text-[40px] ${tone === "danger" ? "text-pc-danger-container" : ""}`}>{value}</p>
        {hint && <p className="mt-2 font-pc-body text-sm opacity-80">{hint}</p>}
      </div>
    );
  }
  return (
    <div className="rounded-[8px] border border-pc-outline-variant bg-pc-card p-5">
      <Eyebrow>{label}</Eyebrow>
      <p className={`mt-2 font-pc-mono text-2xl font-bold leading-none md:text-[28px] ${tone === "danger" ? "text-pc-danger" : "text-pc-ink"}`}>{value}</p>
      {hint && <p className="mt-2 font-pc-body text-sm text-pc-muted">{hint}</p>}
    </div>
  );
}

export function EmptyState({ title, text, action }: { title: string; text: string; action?: React.ReactNode }) {
  return (
    <div className="flex flex-col items-start gap-2 rounded-[8px] border border-dashed border-pc-outline bg-pc-low p-6">
      <p className="font-pc-display text-lg font-semibold text-pc-ink">{title}</p>
      <p className="font-pc-body text-sm text-pc-muted">{text}</p>
      {action}
    </div>
  );
}

export function Notice({ tone = "info", children }: { tone?: "info" | "danger" | "success"; children: React.ReactNode }) {
  const style = tone === "danger" ? "border-pc-danger bg-pc-danger-container text-pc-danger" : tone === "success" ? "border-pc-success bg-pc-card text-pc-success" : "border-pc-ink bg-pc-card text-pc-ink";
  return (
    <p role={tone === "danger" ? "alert" : "status"} className={`rounded-[6px] border-2 px-4 py-3 font-pc-body text-sm ${style}`}>
      {children}
    </p>
  );
}

export const INPUT =
  "h-11 w-full rounded-[6px] border-2 border-pc-ink bg-pc-card px-3 font-pc-body text-sm text-pc-ink placeholder:text-pc-outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-pc-cyan aria-[invalid=true]:border-pc-danger";

/**
 * ADR-116 2026-12-13 addendum: the country a phone is read in, then the number. Native, like the
 * rest of this kit (F1); the countries come from `@/lib/phone` (generated from the storefront's).
 */
export function PhoneField({ value, onChange, invalid, countryLabel }: { value: Phone; onChange: (value: Phone) => void; invalid?: boolean; countryLabel: string }) {
  const countries = phoneCountries();
  return (
    // The columns set the widths: a `w-28` on the select loses to `INPUT`'s own `w-full`.
    <div className="grid grid-cols-[7rem_minmax(0,1fr)] gap-2">
      <select className={INPUT} value={value.country} onChange={(e) => onChange({ ...value, country: e.target.value })} aria-label={countryLabel}>
        {countries.map((c) => (
          <option key={c.code} value={c.code}>
            {c.flag} {c.dialCode} {c.name}
          </option>
        ))}
      </select>
      <input className={INPUT} type="tel" value={value.number} onChange={(e) => onChange({ ...value, number: e.target.value })} autoComplete="tel" required aria-invalid={invalid} />
    </div>
  );
}

/** A read-only field (email, date of birth): `container` fill, muted text, `outline-variant` border. Not a
 * `:read-only` variant, which a `<select>` also matches. */
export const READONLY = "border-pc-outline-variant bg-pc-container text-pc-muted";

export function Field({ label, hint, error, children }: { label: string; hint?: string; error?: string; children: React.ReactNode }) {
  return (
    <label className="block space-y-1.5">
      <Eyebrow>{label}</Eyebrow>
      {children}
      {error ? <span className="block font-pc-body text-xs text-pc-danger">{error}</span> : hint ? <span className="block font-pc-body text-xs text-pc-muted">{hint}</span> : null}
    </label>
  );
}

export function Loading({ label }: { label: string }) {
  return <p className="font-pc-body text-sm text-pc-muted">{label}</p>;
}
