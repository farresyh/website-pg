/** One label and value line of the review modal. `mask` hides the value from session recordings (ADR-151). */
export default function ReviewRow({ k, v, mask }: { k: string; v: string; mask?: boolean }) {
  return (
    <div className="flex items-start justify-between gap-3">
      <span className="text-on-surface-variant">{k}</span>
      <span className="text-right font-semibold" data-clarity-mask={mask ? "true" : undefined}>{v}</span>
    </div>
  );
}
