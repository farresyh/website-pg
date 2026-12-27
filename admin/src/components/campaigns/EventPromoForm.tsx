"use client";

/**
 * ADR-158 decisions 3, 11, 13, 15 and 28: make or edit an event promo. While
 * it is typed, the server tries the discount on every package the brand
 * sells: what an affiliate would earn or lose, or what our margin floor
 * refuses. Every rule is enforced again on save.
 */

import { useEffect, useState } from "react";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { OptionSelect } from "@/components/ui/option-select";
import { Textarea } from "@/components/ui/textarea";
import { Actions, ErrorLine, PackageList, useSubmit } from "@/components/campaigns/form-kit";
import { rm, toSen } from "@/lib/campaigns";
import { isoToKlInput, klInputToIso } from "@/lib/date-range";
import { checkEventPromo, type EventPromo, type EventPromoCheck, type EventPromoValues, type PromoBrand } from "@/lib/event-promos";
import { holdsAcrossPayout } from "@/lib/payout-hold";

const rmInput = (sen: number | null | undefined) => (sen ? (sen / 100).toFixed(2) : "");

export function EventPromoForm({
  brands = [],
  existing = null,
  percentLocked = false,
  onClose,
  onSubmit,
}: {
  brands?: PromoBrand[];
  existing?: EventPromo | null;
  percentLocked?: boolean;
  onClose: () => void;
  onSubmit: (v: EventPromoValues) => Promise<unknown>;
}) {
  const [brandId, setBrandId] = useState(existing?.brand.id ?? brands[0]?.id ?? 0);
  const [name, setName] = useState(existing?.name ?? "");
  const [code, setCode] = useState(existing?.code ?? "");
  const [percent, setPercent] = useState(String(existing?.discount_percent ?? 5));
  const [max, setMax] = useState(rmInput(existing?.max_discount_sen));
  const [min, setMin] = useState(rmInput(existing?.min_order_sen));
  const [budget, setBudget] = useState(rmInput(existing?.budget_sen));
  const [startsAt, setStartsAt] = useState(isoToKlInput(existing?.starts_at ?? new Date().toISOString()));
  const [endsAt, setEndsAt] = useState(isoToKlInput(existing?.ends_at ?? null));
  const [note, setNote] = useState("");
  const { error, busy, run } = useSubmit(onClose);
  const paidByAffiliate = existing?.paid_by_affiliate ?? brands.find((b) => b.id === brandId)?.paid_by_affiliate ?? false;

  return (
    <form
      className="space-y-4"
      onSubmit={(e) => {
        e.preventDefault();
        void run(() =>
          onSubmit({
            ...(existing ? {} : { affiliate_id: brandId, code: code.trim().toUpperCase(), agreement_note: note.trim() || null }),
            ...(percentLocked ? {} : { discount_percent: Number(percent) }),
            name: name.trim(),
            max_discount_sen: toSen(max),
            min_order_sen: toSen(min),
            budget_sen: toSen(budget) ?? 0,
            starts_at: klInputToIso(startsAt),
            ends_at: klInputToIso(endsAt),
          }),
        );
      }}
    >
      {!existing && (
        <div>
          <Label htmlFor="promo-brand">Shop</Label>
          <OptionSelect id="promo-brand" className="w-full" ariaLabel="Shop" value={String(brandId)} onChange={(v) => setBrandId(Number(v))} options={brands.map((b) => ({ value: String(b.id), label: b.name }))} />
          <p className="mt-1 text-theme-xs text-ink-muted">
            {paidByAffiliate ? "The affiliate pays: each discount comes off its commission, and the budget is held from its balance." : "Our own shop: each discount comes off our profit."}
          </p>
        </div>
      )}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <Label htmlFor="promo-name">Name</Label>
          <Input id="promo-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} placeholder="Christmas 2026" required />
        </div>
        <div>
          <Label htmlFor="promo-code">Code</Label>
          <Input id="promo-code" value={code} onChange={(e) => setCode(e.target.value.toUpperCase())} disabled={existing !== null} maxLength={20} placeholder="XMAS5" required className="font-mono uppercase" />
        </div>
      </div>
      {!existing && <p className="text-theme-xs text-ink-muted">The code is 3 to 20 letters and digits, and is never used again after this promo.</p>}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <Label htmlFor="promo-percent">Discount (%)</Label>
          <Input id="promo-percent" inputMode="decimal" value={percent} onChange={(e) => setPercent(e.target.value)} disabled={percentLocked} required />
          {percentLocked && <p className="mt-1 text-theme-xs text-ink-muted">Fixed: this code has been used. A new offer is a new promo.</p>}
        </div>
        <div>
          <Label htmlFor="promo-budget">Budget (RM)</Label>
          <Input id="promo-budget" inputMode="decimal" value={budget} onChange={(e) => setBudget(e.target.value)} placeholder="300.00" required />
        </div>
        <div>
          <Label htmlFor="promo-max">Max per order (RM, optional)</Label>
          <Input id="promo-max" inputMode="decimal" value={max} onChange={(e) => setMax(e.target.value)} placeholder="No limit" />
        </div>
        <div>
          <Label htmlFor="promo-min">Minimum order (RM, optional)</Label>
          <Input id="promo-min" inputMode="decimal" value={min} onChange={(e) => setMin(e.target.value)} placeholder="No minimum" />
        </div>
        <div>
          <Label htmlFor="promo-starts">Starts (Malaysia time)</Label>
          <Input id="promo-starts" type="datetime-local" value={startsAt} onChange={(e) => setStartsAt(e.target.value)} required />
        </div>
        <div>
          <Label htmlFor="promo-ends">Ends (Malaysia time)</Label>
          <Input id="promo-ends" type="datetime-local" value={endsAt} onChange={(e) => setEndsAt(e.target.value)} required />
        </div>
      </div>
      {paidByAffiliate && holdsAcrossPayout(klInputToIso(endsAt)) && (
        <p className="rounded-lg bg-warning-surface px-3 py-2 text-theme-xs text-warning-ink">
          This promo is still open on the 1st, when the monthly payout opens. The money it holds then stays out of that payout, and what is left over joins the next one.
        </p>
      )}
      {!existing && paidByAffiliate && (
        <div>
          <Label htmlFor="promo-note">How the affiliate agreed</Label>
          <Textarea id="promo-note" value={note} onChange={(e) => setNote(e.target.value)} maxLength={1000} rows={2} placeholder="WhatsApp, 9 Dec: agreed to 5% with a RM300 budget" required />
          <p className="mt-1 text-theme-xs text-ink-muted">Its balance pays for this promo, so keep a record. Only admins see it.</p>
        </div>
      )}
      <PackageCheck brandId={brandId} percent={Number(percent)} max={toSen(max)} min={toSen(min)} />
      <ErrorLine error={error} />
      <Actions busy={busy} onClose={onClose} label={existing ? "Save promo" : "Create promo"} />
    </form>
  );
}

function PackageCheck({ brandId, percent, max, min }: { brandId: number; percent: number; max: number | null; min: number | null }) {
  const [check, setCheck] = useState<EventPromoCheck | null>(null);

  useEffect(() => {
    if (!(percent > 0) || !brandId) return;
    let current = true;
    const t = setTimeout(() => {
      checkEventPromo({ affiliate_id: brandId, discount_percent: percent, max_discount_sen: max, min_order_sen: min }).then(
        (r) => current && setCheck(r),
        () => current && setCheck(null),
      );
    }, 300);
    return () => {
      current = false;
      clearTimeout(t);
    };
  }, [brandId, percent, max, min]);

  if (check === null) return null;

  return (
    <div className="space-y-2 rounded-lg border border-border bg-subtle p-3 text-theme-xs text-ink-muted" aria-live="polite">
      {check.available_sen !== null && (
        <p>
          Available in the affiliate&apos;s balance: <b className="font-medium text-ink">{rm(check.available_sen)}</b>, after payouts, event promos and tier fees.
        </p>
      )}
      {check.packages === 0 ? (
        <p>No package reaches this minimum order.</p>
      ) : (
        <>
          {check.lowest_profit_sen !== null && (
            <p>
              Per order, the affiliate&apos;s commission after the discount is <b className="font-medium text-ink">{rm(check.lowest_profit_sen)}</b> to <b className="font-medium text-ink">{rm(check.highest_profit_sen)}</b>.
            </p>
          )}
          {check.losing.length > 0 && (
            <div>
              <p className="font-medium text-ink">
                The affiliate loses money on {check.losing.length} of {check.packages} packages:
              </p>
              <PackageList rows={check.losing} detail={(p) => rm(p.affiliate_profit_sen)} />
            </div>
          )}
          {check.refused.length > 0 && (
            <div>
              <p className="font-medium text-ink">
                The code is refused on {check.refused.length} of {check.packages} packages{check.paid_by_affiliate ? "" : " (below our minimum margin)"}:
              </p>
              <PackageList rows={check.refused} />
            </div>
          )}
          {check.losing.length + check.refused.length === 0 && (
            <p>{check.paid_by_affiliate ? "The affiliate earns or breaks even on every package." : "Every package keeps at least our minimum margin."}</p>
          )}
          {check.below_minimum > 0 && <p>{check.below_minimum} cheaper packages are under the minimum order.</p>}
        </>
      )}
    </div>
  );
}
