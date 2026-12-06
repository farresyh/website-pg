/** ADR-064 — the Stitch section-header rhythm: a heavy display heading. */
export default function SectionHeading({ title, className = "" }: { title: string; className?: string }) {
  return (
    <div className={`mb-6 flex flex-wrap items-end justify-between gap-3 ${className}`}>
      <h2 className="font-display text-headline-md tracking-tight lg:text-headline-lg">{title}</h2>
    </div>
  );
}
