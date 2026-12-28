import { StatusText } from "@/components/orders/StatusText";
import { needLabel, type Readiness } from "@/lib/readiness";

/** One cell of the Affiliates and Resellers lists: ready, waiting on you, or what is still open. */
export default function ReadinessCell({ readiness }: { readiness: Readiness | null | undefined }) {
  if (!readiness) return <span className="text-ink-subtle">—</span>;
  if (readiness.ready) return <StatusText severity="success">Ready</StatusText>;
  if (readiness.waiting_on_us) return <StatusText severity="warn">Awaiting your approval</StatusText>;
  // Every step is done but the account is switched off, which the Status column says.
  if (readiness.needs.length === 0) return <span className="text-theme-sm text-ink-muted">Setup done</span>;

  return <span className="text-theme-sm text-ink-muted">Needs: {readiness.needs.map(needLabel).join(", ")}</span>;
}
