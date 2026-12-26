/** Covers the page while the browser leaves for the payment page, so it never looks stuck (ADR-071 PR3). */
export default function RedirectingOverlay() {
  return (
    <div
      className="fixed inset-0 z-[70] flex flex-col items-center justify-center gap-4 bg-surface/95 backdrop-blur-sm"
      role="status"
      aria-live="polite"
    >
      <span className="h-10 w-10 animate-spin rounded-full border-[3px] border-ink border-t-transparent" aria-hidden="true" />
      <p className="font-display text-lg font-bold uppercase tracking-tight">Taking you to payment…</p>
      <p className="text-sm text-on-surface-variant">Please don&apos;t close this window.</p>
    </div>
  );
}
