/**
 * ADR-140 2026-11-22 addendum (2): the one wording of the rule for text every
 * brand renders (FAQ, Default Meta, Meta Templates, a game's SEO overrides).
 * The backend refuses the primary's name (`SharedBrandText`); a promise of a
 * feature only some brands offer cannot be checked by a machine, so this says it.
 */
export default function SharedTextNote({ className = "" }: { className?: string }) {
  return (
    <p className={`rounded-lg bg-warning-50 px-3 py-2 text-theme-xs text-warning-600 dark:bg-warning-500/15 dark:text-warning-400 ${className}`}>
      Every brand shows this text. Write <code>{"{store_name}"}</code> for the brand&apos;s name (PekanGame is refused), and
      don&apos;t promise what only some brands offer, such as Membership or Joki.
    </p>
  );
}
