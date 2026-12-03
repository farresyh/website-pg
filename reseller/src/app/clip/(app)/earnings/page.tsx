"use client";

import { useEffect, useState } from "react";
import { LadderCard, monthLabel, NextPayoutCard } from "@/components/clip/blocks";
import { useClip } from "@/components/clip/ClipLocale";
import { Badge, Button, Card, EmptyState, Field, INPUT, Loading, Mono, Notice, PageTitle, rm } from "@/components/clip/kit";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { ClipApiError, getOverview, getPayouts, updateBank, type BankForm, type Overview, type PayoutsPayload } from "@/lib/clip/api";
import { fill } from "@/lib/clip/i18n";

/**
 * ADR-148 F3, F6, W2–W4 (FigCraft v2 "05 Earnings & payouts"): the ladder and next payout, the
 * payout details the clipper writes (masked once saved; changes are emailed), the rules from the
 * server, and the history (abroad rows show gross, TT fee and amount sent).
 */
export default function ClipEarningsPage() {
  const { locale, t } = useClip();
  const e = t.site.earnings;
  const session = useClipSession();
  const rules = useClipRules();
  const [overview, setOverview] = useState<Overview | null>(null);
  const [payouts, setPayouts] = useState<PayoutsPayload | null>(null);
  const [failed, setFailed] = useState(false);
  const [editing, setEditing] = useState(false);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    if (!session) return;
    (async () => {
      try {
        const [o, p] = await Promise.all([getOverview(session.token), getPayouts(session.token)]);
        setOverview(o);
        setPayouts(p);
      } catch {
        setFailed(true);
      }
    })();
  }, [session]);

  if (failed) return <Notice tone="danger">{t.common.networkError}</Notice>;
  if (!overview || !payouts || !session) return <Loading label={t.common.loading} />;

  const bank = payouts.bank;
  const abroad = bank !== null && bank.bank_country !== "MY";
  const statusBadge = (status: string) =>
    status === "completed" ? <Badge kind="paid">{t.site.ladder.paid}</Badge> : status === "rejected" ? <Badge kind="unavailable">{e.statusRejected}</Badge> : <Badge kind="in_payout">{t.site.ladder.inPayout}</Badge>;

  return (
    <div className="space-y-8">
      <PageTitle title={t.nav.earnings} lead={e.lead} />

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_352px]">
        <LadderCard ladder={overview.ladder} rules={rules} />
        <NextPayoutCard next={overview.next_payout} rules={rules} />
      </div>

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_352px]">
        <Card className="p-5 md:p-6">
          <div id="payout-details" className="flex scroll-mt-6 items-center justify-between gap-3">
            <h2 className="font-pc-display text-xl font-semibold">{e.details}</h2>
            {!editing && (
              <Button onClick={() => (setEditing(true), setSaved(false))}>{bank ? e.edit : t.site.overview.addBank}</Button>
            )}
          </div>
          {saved && (
            <div className="mt-4">
              <Notice tone="success">{e.saved}</Notice>
            </div>
          )}
          {editing ? (
            <BankDetailsForm
              token={session.token}
              initial={bank}
              onCancel={() => setEditing(false)}
              onSaved={(p) => {
                setPayouts(p);
                setEditing(false);
                setSaved(true);
              }}
            />
          ) : bank ? (
            <div className="mt-4 rounded-[8px] border-2 border-pc-ink bg-pc-fixed p-4">
              <p className="font-semibold text-pc-on-fixed">{abroad ? fill(e.byTT, { fee: rm(payouts.transfer_fee) }) : e.byDuitNow}</p>
              <Mono className="mt-1 block text-sm">
                {bank.bank_name} · {bank.bank_account_no} · {bank.bank_account_holder}
                {abroad && bank.swift_bic ? ` · ${bank.swift_bic} · ${bank.bank_country}` : ""}
              </Mono>
            </div>
          ) : (
            <p className="mt-4 text-sm text-pc-muted">{e.noDetails}</p>
          )}
          <Mono className="mt-4 block text-sm text-pc-muted">{e.emailed}</Mono>
        </Card>

        <Card className="h-fit p-5 md:p-6">
          <h2 className="font-pc-display text-xl font-semibold">{e.rules}</h2>
          {rules && (
            <ul className="mt-3 list-disc space-y-1.5 pl-5 text-sm">
              <li>{fill(e.rule1, { first: rules.payout_first_day, last: rules.payout_last_day })}</li>
              <li>{fill(e.rule2, { my: rm(rules.payout_min_my_sen), abroad: rm(rules.payout_min_foreign_sen) })}</li>
              {!rules.platform_fee && <li>{e.rule3}</li>}
              <li>{e.rule4}</li>
            </ul>
          )}
        </Card>
      </div>

      <Card as="div" className="overflow-hidden">
        <h2 className="p-5 font-pc-display text-xl font-semibold md:p-6">{e.history}</h2>
        {payouts.payouts.length === 0 ? (
          <div className="px-5 pb-6 md:px-6">
            <EmptyState title={e.noPayoutsTitle} text={fill(e.noPayoutsText, { first: rules?.payout_first_day ?? "", last: rules?.payout_last_day ?? "" })} />
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="border-y-2 border-pc-ink bg-pc-container">
                <tr>
                  {[e.period, e.paidOn, e.bankName, e.number, e.amount, e.status].map((h, i) => (
                    <th key={i} scope="col" className={`px-5 py-3 text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted ${i === 4 ? "text-right" : ""}`}>
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y-2 divide-pc-outline-variant">
                {payouts.payouts.map((p) => {
                  const foreign = p.method.bank_country !== null && p.method.bank_country !== "MY";
                  return (
                    <tr key={p.id}>
                      <td className="px-5 py-4 font-semibold">
                        {monthLabel(p.payout_period, locale)}
                        {foreign && p.transfer_fee_sen > 0 && (
                          <Mono className="block text-xs font-normal text-pc-muted">
                            {e.gross} {rm(p.amount_sen)} − {e.fee} {rm(p.transfer_fee_sen)}
                          </Mono>
                        )}
                      </td>
                      <td className="px-5 py-4">
                        <Mono>{p.transferred_on ?? "—"}</Mono>
                      </td>
                      <td className="px-5 py-4">
                        <Mono>
                          {p.method.bank_name} · {p.method.bank_account_no}
                        </Mono>
                      </td>
                      <td className="px-5 py-4">
                        <Mono>#{p.id}</Mono>
                      </td>
                      <td className="px-5 py-4 text-right">
                        <Mono className="font-bold">{rm(foreign ? p.sent_sen : p.amount_sen)}</Mono>
                        {foreign && <Mono className="block text-xs text-pc-muted">{e.sent}</Mono>}
                      </td>
                      <td className="px-5 py-4">{statusBadge(p.status)}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  );
}

/** F6, W3: the clipper writes their own payout details; Malaysia, or abroad with SWIFT and the bank's country. */
function BankDetailsForm({
  token,
  initial,
  onCancel,
  onSaved,
}: {
  token: string;
  initial: PayoutsPayload["bank"];
  onCancel: () => void;
  onSaved: (p: PayoutsPayload) => void;
}) {
  const { t } = useClip();
  const e = t.site.earnings;
  // Saved account numbers come back masked, so they are never prefilled.
  const [form, setForm] = useState<BankForm>({
    legal_name: initial?.legal_name ?? "",
    bank_name: initial?.bank_name ?? "",
    bank_account_no: "",
    bank_account_holder: initial?.bank_account_holder ?? "",
    bank_country: initial?.bank_country ?? "MY",
    swift_bic: initial?.swift_bic ?? "",
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof BankForm, value: string) => setForm((f) => ({ ...f, [key]: value }));
  const err = (key: string) => errors[key]?.[0];
  const abroad = form.bank_country !== "MY";

  async function submit(ev: React.FormEvent) {
    ev.preventDefault();
    setBusy(true);
    setErrors({});
    try {
      onSaved(await updateBank(token, { ...form, swift_bic: abroad ? form.swift_bic : null }));
    } catch (error) {
      setErrors(error instanceof ClipApiError && error.errors ? error.errors : { bank_name: [t.common.networkError] });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={submit} className="mt-4 space-y-4" noValidate>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label={e.legalName} error={err("legal_name")}>
          <input className={INPUT} value={form.legal_name} onChange={(ev) => set("legal_name", ev.target.value)} autoComplete="name" required />
        </Field>
        <Field label={e.bankCountry} error={err("bank_country")}>
          <select className={INPUT} value={form.bank_country} onChange={(ev) => set("bank_country", ev.target.value)}>
            <option value="MY">Malaysia</option>
            <option value="ID">Indonesia</option>
          </select>
        </Field>
        <Field label={e.bankName} error={err("bank_name")}>
          <input className={INPUT} value={form.bank_name} onChange={(ev) => set("bank_name", ev.target.value)} required />
        </Field>
        <Field label={e.accountNo} error={err("bank_account_no")}>
          <input className={INPUT} value={form.bank_account_no} onChange={(ev) => set("bank_account_no", ev.target.value)} inputMode="numeric" autoComplete="off" required />
        </Field>
        <Field label={e.holder} error={err("bank_account_holder")}>
          <input className={INPUT} value={form.bank_account_holder} onChange={(ev) => set("bank_account_holder", ev.target.value)} required />
        </Field>
        {abroad && (
          <Field label={e.swift} error={err("swift_bic")}>
            <input className={INPUT} value={form.swift_bic ?? ""} onChange={(ev) => set("swift_bic", ev.target.value.toUpperCase())} autoComplete="off" required />
          </Field>
        )}
      </div>
      <div className="flex flex-wrap gap-3">
        <Button type="submit" variant="primary" disabled={busy}>
          {e.save}
        </Button>
        <Button variant="text" onClick={onCancel} disabled={busy}>
          {e.cancel}
        </Button>
      </div>
    </form>
  );
}
