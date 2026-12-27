"use client";

import { useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { placeOrder, type OrderQuote, type RepeatOrder } from "@/lib/ordering";
import { formatRm } from "@/lib/format";
import { ErrorNote, Panel, buttonClass } from "@/components/composites";
import { Button } from "@/components/ui/button";
import { notify } from "@/components/ui/toast";

/** ADR-159 decisions 10 to 13: the name, the price and the balance after, then one press. */
export default function ConfirmOrder({ quote: shown, idempotencyKey, onBack }: { quote: OrderQuote; idempotencyKey: string; onBack: () => void }) {
  const router = useRouter();
  const [quote, setQuote] = useState(shown);
  const [acceptRepeat, setAcceptRepeat] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [placing, setPlacing] = useState(false);

  const after = quote.balance_sen - quote.price_sen;

  async function place() {
    const session = getClientSession();
    if (!session) return;

    setError(null);
    setPlacing(true);
    try {
      const { order_number } = await placeOrder(session.token, quote, idempotencyKey, acceptRepeat);
      notify.success("Order placed", order_number);
      router.push(`/orders/${encodeURIComponent(order_number)}`);
    } catch (err) {
      setPlacing(false);
      if (!(err instanceof ApiError)) {
        setError("We did not get an answer. Press Place order again: the same order is never charged twice.");
        return;
      }
      setError(err.message);
      if (err.code === "price_changed") setQuote((q) => ({ ...q, price_sen: err.details?.price_sen as number }));
      if (err.code === "repeat_order") setQuote((q) => ({ ...q, repeat_of: err.details?.repeat_of as RepeatOrder }));
    }
  }

  const rows: [string, React.ReactNode][] = [
    ["Game", quote.game_name],
    ["Package", quote.package_name],
    ["Player ID", <span key="id" className="font-mono">{quote.server_id ? `${quote.player_id} (${quote.server_id})` : quote.player_id}</span>],
    ["Player name", quote.nickname ?? <span key="name" className="text-warning-ink">{quote.id_checked ? "Found, no name shown" : "Not checked"}</span>],
    ["Price", formatRm(quote.price_sen)],
    ["Balance now", formatRm(quote.balance_sen)],
    ["Balance after", <span key="after" className={after < 0 ? "text-danger-ink" : ""}>{after < 0 ? "Not enough" : formatRm(after)}</span>],
  ];

  return (
    <Panel className="max-w-xl">
      <div className="p-5">
        {error && <ErrorNote message={error} />}
        <dl className="divide-y divide-border">
          {rows.map(([label, value]) => (
            <div key={label} className="flex items-baseline justify-between gap-4 py-2.5">
              <dt className="shrink-0 text-[13px] text-ink-subtle">{label}</dt>
              <dd className="min-w-0 break-words text-right text-sm font-semibold text-ink">{value}</dd>
            </div>
          ))}
        </dl>

        {!quote.id_checked && (
          <p className="mt-4 rounded-lg bg-warning-surface px-4 py-3 text-sm text-warning-ink">
            We could not check this player ID. Read it again: a top-up sent to the wrong player cannot be taken back.
          </p>
        )}

        {quote.repeat_of && (
          <label className="mt-4 flex cursor-pointer items-start gap-3 rounded-lg bg-warning-surface px-4 py-3 text-sm text-warning-ink">
            <input type="checkbox" checked={acceptRepeat} onChange={(e) => setAcceptRepeat(e.target.checked)} className="mt-0.5 h-4 w-4 accent-cyan-600" />
            <span>
              You ordered this for the same player a few minutes ago (<span className="font-mono">{quote.repeat_of.order_number}</span>). Yes, order it again.
            </span>
          </label>
        )}

        <div className="mt-5 flex flex-wrap gap-2">
          {after < 0 ? (
            <Link href="/balance" className={buttonClass("primary")}>
              Add Balance
            </Link>
          ) : (
            <Button type="button" onClick={() => void place()} disabled={placing || (quote.repeat_of !== null && !acceptRepeat)}>
              {placing ? "Placing…" : `Place order · ${formatRm(quote.price_sen)}`}
            </Button>
          )}
          <Button type="button" variant="outlined" severity="secondary" onClick={onBack} disabled={placing}>
            Back
          </Button>
        </div>
      </div>
    </Panel>
  );
}
