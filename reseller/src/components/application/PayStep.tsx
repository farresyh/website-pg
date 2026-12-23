"use client";

import { useEffect, useState } from "react";
import { buttonClass, ErrorNote, Panel } from "@/components/composites";
import { PaymentMark, PoweredByChip } from "@/components/shell/PaymentMark";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { payFirstTopup, type StageTwo } from "@/lib/application";
import { formatRm } from "@/lib/format";
import { resellerTerms } from "@/lib/reseller-terms";
import { listPaymentChannels, type PaymentChannel } from "@/lib/reseller-portal";
import { scrollNext } from "@/lib/scroll-next";

/**
 * ADR-133 2026-12-23 addendum, decisions 4, 5, 8 and 12: choose a tier, accept the reseller terms
 * and pay the tier's fixed first top-up. The amount is the server's; this page only shows it. An
 * unfinished payment can be continued until it closes, then a new one started.
 */
export default function PayStep({ token, application, privacyConsent }: { token: string; application: StageTwo; privacyConsent: boolean }) {
  const tiers = application.tiers ?? [];
  const samples = application.samples;
  const pending = application.pending_payment ?? null;
  const [tierId, setTierId] = useState<number | null>(null);
  const [channels, setChannels] = useState<PaymentChannel[] | null>(null);
  const [channelCode, setChannelCode] = useState("");
  const [terms, setTerms] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    listPaymentChannels().then(
      (result) => {
        setChannels(result);
        setChannelCode(result[0]?.channel_code ?? "");
      },
      () => setChannels([]),
    );
  }, []);

  if (pending) {
    const closes = pending.expires_at ? new Date(pending.expires_at).toLocaleTimeString("en-MY", { hour: "numeric", minute: "2-digit" }) : null;
    return (
      <Panel title="Your payment is not finished">
        <div className="space-y-4 p-5 text-sm text-ink-muted">
          <p>
            You started paying {formatRm(pending.amount_sen)}
            {pending.tier_name ? ` for ${pending.tier_name}` : ""}. Finish it on the payment page; your account opens as soon as it is paid.
            {closes ? ` It closes at ${closes}; after that you can choose a tier and pay again.` : ""}
          </p>
          {pending.checkout_url && (
            <a href={pending.checkout_url} className={buttonClass("primary")}>
              Continue payment
            </a>
          )}
        </div>
      </Panel>
    );
  }

  const chosen = tiers.find((t) => t.id === tierId) ?? null;
  const ready = chosen !== null && channelCode !== "" && terms && privacyConsent && !busy;

  async function pay() {
    if (!chosen) return;
    setBusy(true);
    setError(null);
    try {
      const attempt = await payFirstTopup(token, chosen.id, channelCode, null);
      if (attempt.checkout_url) window.location.assign(attempt.checkout_url);
      else setError("The payment page could not be opened. Please try again.");
    } catch (err) {
      setError(err instanceof ApiError ? (err.errors ? Object.values(err.errors)[0]?.[0] ?? err.message : err.message) : "Could not reach the server. Please try again.");
      setBusy(false);
    }
  }

  return (
    <div className="space-y-6">
      <Panel>
        <div className="space-y-4 p-5">
          {tiers.length === 0 ? (
            <ErrorNote message="Sign-up payments are paused right now. Please contact us to open your account." />
          ) : (
            <>
              <div className="grid gap-3 sm:grid-cols-3">
                {tiers.map((tier) => {
                  const checked = tier.id === tierId;
                  return (
                    <label
                      key={tier.id}
                      className={`flex cursor-pointer flex-col gap-1 rounded-md border bg-surface px-4 py-3 ${
                        checked ? "border-cyan-600 shadow-[inset_0_0_0_1px_var(--color-cyan-600)]" : "border-border-control hover:bg-subtle"
                      }`}
                    >
                      <span className="flex items-center gap-2">
                        <input type="radio" name="tier" checked={checked} onChange={() => {
                            setTierId(tier.id);
                            if (!terms) scrollNext(document.getElementById("signup-terms"));
                          }} className="h-4 w-4 accent-cyan-600" />
                        <span className="text-sm font-semibold text-ink">{tier.name}</span>
                      </span>
                      <span className="text-theme-xs text-ink-muted">First payment {formatRm(tier.first_topup_sen)}</span>
                    </label>
                  );
                })}
              </div>
              {samples && samples.packages.length > 0 && (
                <div className="overflow-x-auto rounded-md border border-border">
                  <table className="w-full text-theme-xs">
                    <caption className="px-3 py-2 text-left font-medium text-ink-muted">Sample prices{samples.game ? ` · ${samples.game}` : ""}</caption>
                    <thead className="bg-subtle text-ink-muted">
                      <tr>
                        <th className="px-3 py-2 text-left font-medium">Package</th>
                        {tiers.map((t) => (
                          <th key={t.id} className="px-3 py-2 text-right font-medium">
                            {t.name}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                      {samples.packages.map((p) => (
                        <tr key={p.name}>
                          <td className="px-3 py-2 text-ink">{p.name}</td>
                          {tiers.map((t) => {
                            const price = p.prices.find((x) => x.tier_id === t.id);
                            return (
                              <td key={t.id} className="px-3 py-2 text-right text-ink">
                                {price ? formatRm(price.price_sen) : "—"}
                              </td>
                            );
                          })}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </>
          )}
        </div>
      </Panel>

      <div id="signup-terms" className="scroll-mt-4">
      <Panel title="Reseller terms">
        <div className="space-y-4 p-5">
          <ul className="space-y-2.5 rounded-lg border border-border bg-subtle px-4 py-3">
            {resellerTerms().map((term) => (
              <li key={term.title} className="text-theme-xs leading-5 text-ink-muted">
                <b className="font-semibold text-ink">{term.title}.</b> {term.body}
              </li>
            ))}
          </ul>
          <label className="flex items-start gap-2.5 text-sm text-ink">
            <input type="checkbox" className="mt-1" checked={terms} onChange={(e) => {
              setTerms(e.target.checked);
              if (e.target.checked) scrollNext(document.getElementById("signup-pay"), "center");
            }} />
            <span>I accept the reseller terms. / Saya menerima terma reseller.</span>
          </label>
        </div>
      </Panel>
      </div>

      <Panel title="Pay">
        <div className="space-y-4 p-5">
          {error && <ErrorNote message={error} />}
          {channels === null ? (
            <p className="text-sm text-ink-muted">Loading payment methods…</p>
          ) : channels.length === 0 ? (
            <ErrorNote message="Online payment is paused right now. Please contact us to open your account." />
          ) : (
            <fieldset className="grid gap-2 sm:grid-cols-2">
              <legend className="mb-2 text-[13px] font-semibold text-ink">Pay with</legend>
              {channels.map((c) => (
                <label
                  key={c.channel_code}
                  className={`flex min-h-14 cursor-pointer items-center gap-2.5 rounded-md border bg-surface px-3 py-2.5 ${
                    channelCode === c.channel_code ? "border-cyan-600 shadow-[inset_0_0_0_1px_var(--color-cyan-600)]" : "border-border-control hover:bg-subtle"
                  }`}
                >
                  <input type="radio" name="channel" checked={channelCode === c.channel_code} onChange={() => setChannelCode(c.channel_code)} className="h-4 w-4 accent-cyan-600" />
                  <PaymentMark channelCode={c.channel_code} category={c.category} />
                  <span className="min-w-0 text-[13px] font-semibold text-ink">{c.label}</span>
                </label>
              ))}
            </fieldset>
          )}
          <div className="flex flex-col gap-1.5 rounded-md bg-subtle px-3.5 py-3 text-[13px]">
            <span className="flex justify-between gap-3">
              <span className="text-ink-muted">Added to your Purchase Balance</span>
              <b className="text-[15px] text-ink">{chosen ? formatRm(chosen.first_topup_sen) : "—"}</b>
            </span>
            <span className="flex justify-between gap-3 text-xs text-ink-subtle">
              <span>Payment fee</span>
              <span className="text-right">Shown on the payment page before you pay</span>
            </span>
          </div>
          <Button id="signup-pay" type="button" onClick={pay} disabled={!ready} className="h-11 w-full text-sm">
            {busy ? "Opening secure payment…" : chosen ? `Pay ${formatRm(chosen.first_topup_sen)}` : "Choose a tier to pay"}
          </Button>
          {!ready && !busy && (
            <p className="text-center text-theme-xs text-ink-subtle">
              {!chosen ? "Choose a tier." : !terms ? "Accept the reseller terms." : !privacyConsent ? "Tick the privacy box above." : ""}
            </p>
          )}
          <p className="flex flex-wrap items-center justify-center gap-2 text-center text-xs text-ink-subtle">
            Payments processed by <PoweredByChip />
          </p>
        </div>
      </Panel>
    </div>
  );
}
