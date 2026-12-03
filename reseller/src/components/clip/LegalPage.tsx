import type { LegalDoc } from "@/lib/clip/legal";

/** ADR-148 (PekanClip): Terms and Privacy, rendered on the server so they read without JavaScript. */
export default function LegalPage({ doc }: { doc: LegalDoc }) {
  return (
    <article className="mx-auto max-w-2xl space-y-6">
      <header>
        <h1 className="font-pc-display text-[32px] font-bold tracking-[-0.02em] text-pc-ink">{doc.title}</h1>
        <p className="mt-1 text-sm text-pc-muted">{doc.updated}</p>
      </header>
      {doc.sections.map((section) => (
        <section key={section.heading} className="space-y-2">
          <h2 className="text-base font-pc-display font-semibold text-pc-ink">{section.heading}</h2>
          {section.body.map((paragraph) => (
            <p key={paragraph} className="text-sm leading-6 text-pc-muted">
              {paragraph}
            </p>
          ))}
        </section>
      ))}
    </article>
  );
}
