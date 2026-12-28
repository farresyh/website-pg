"use client";

/**
 * ADR-083 2026-10-10 addendum, decision 3 — one form for every manual
 * posting type. The admin always types plain positive RM amounts; this
 * builds the signed lines each type needs. The backend re-checks every
 * rule (signs, sums, required fields, the repayment cap) and its 422
 * message is shown as-is.
 */

import { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { OptionSelect } from "@/components/ui/option-select";
import { Input } from "@/components/ui/input";
import { todayInKL } from "@/lib/date-range";
import { ApiError, fieldError } from "@/lib/api-client";
import { DuplicateReason } from "@/components/accounting/DuplicateReason";
import { termsLabel } from "@/lib/campaigns";
import { notify } from "@/components/ui/toast";
import {
  previewCampaignPayment,
  recordPosting,
  rmToSen,
  type BudgetEnvelope,
  type BudgetEnvelopeIndex,
  type CampaignPaymentPreview,
  type PostingLine,
  type PostingType,
} from "@/lib/budget-envelopes";
import { rmAccounting as formatRm } from "@/components/accounting/summaryLines";

const HINTS: Record<PostingType, string> = {
  funding: "Money a director lends the company, or pays in as share capital. Split it across envelopes in this one entry.",
  transfer: "Move budget from one envelope to another. The total stays the same.",
  expense: "A business cost paid from company money.",
  director_paid_expense: "A business cost a director paid from their own pocket. The envelope's budget is used, and the company now owes that director.",
  repayment: "The company pays back part of a director's loan. Cannot exceed what is owed. One bank debit can come from several envelopes.",
  distribution: "A dividend paid out to a shareholder.",
};

interface Props {
  index: BudgetEnvelopeIndex;
  defaultEnvelopeId: number | null;
  onRecorded: () => Promise<void> | void;
}

export function PostingForm({ index, defaultEnvelopeId, onRecorded }: Props) {
  const active = index.envelopes.filter((e) => e.is_active);
  const firstId = defaultEnvelopeId ?? active[0]?.id ?? 0;

  const [type, setType] = useState<PostingType>("expense");
  const [envelopeId, setEnvelopeId] = useState(firstId);
  const [toEnvelopeId, setToEnvelopeId] = useState(active.find((e) => e.id !== firstId)?.id ?? 0);
  const [amount, setAmount] = useState("");
  const [splits, setSplits] = useState<Record<number, string>>({});
  const [counterparty, setCounterparty] = useState("");
  const [fundType, setFundType] = useState("loan");
  const [expenseCategory, setExpenseCategory] = useState("");
  const [transactionDate, setTransactionDate] = useState(todayInKL());
  const [description, setDescription] = useState("");
  const [referenceNo, setReferenceNo] = useState("");
  const [receipt, setReceipt] = useState<File | null>(null);
  const [campaignId, setCampaignId] = useState(0);
  const [fetchedPreview, setFetchedPreview] = useState<{ key: string; preview: CampaignPaymentPreview } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [formKey, setFormKey] = useState(() => crypto.randomUUID());
  const [duplicate, setDuplicate] = useState<string | null>(null);
  const [duplicateReason, setDuplicateReason] = useState("");

  // One payment, several envelopes: a loan received, or one bank debit that repays a director.
  const isSplit = type === "funding" || type === "repayment";
  const needsDirector = type === "funding" || type === "director_paid_expense" || type === "repayment" || type === "distribution";
  const needsCategory = type === "expense" || type === "director_paid_expense";
  const owed = index.loan_balances.find((b) => b.counterparty === counterparty)?.balance_sen;
  const splitTotal = Object.values(splits).reduce((sum, v) => sum + (Number.isFinite(rmToSen(v)) ? rmToSen(v) : 0), 0);
  // ADR-118 V12: a KOL fee is an Advertising expense tagged to its campaign.
  const canTagCampaign = needsCategory && expenseCategory === "advertising" && index.campaigns.length > 0;
  const taggedCampaign = canTagCampaign ? index.campaigns.find((c) => c.id === campaignId) : undefined;
  const amountSen = rmToSen(amount);

  // A preview belongs to one campaign, amount and date; a stale one is never shown.
  const previewKey = taggedCampaign && Number.isFinite(amountSen) && amountSen >= 1 ? `${taggedCampaign.id}:${amountSen}:${transactionDate}` : null;
  const campaignPreview = fetchedPreview && fetchedPreview.key === previewKey ? fetchedPreview.preview : null;

  useEffect(() => {
    if (!previewKey || !taggedCampaign) return;
    let cancelled = false;
    previewCampaignPayment(taggedCampaign.id, amountSen, transactionDate)
      .then((preview) => {
        if (!cancelled) setFetchedPreview({ key: previewKey, preview });
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [previewKey, taggedCampaign, amountSen, transactionDate]);

  function buildLines(): PostingLine[] | string {
    if (isSplit) {
      const sign = type === "funding" ? 1 : -1;
      const lines = Object.entries(splits)
        .filter(([, rm]) => rm.trim() !== "")
        .map(([id, rm]) => ({ budget_envelope_id: Number(id), amount_sen: sign * rmToSen(rm) }));
      if (lines.length === 0) return "Enter the amount for at least one envelope.";
      if (lines.some((l) => !Number.isFinite(l.amount_sen) || sign * l.amount_sen < 1)) return "Each envelope amount must be a valid RM amount.";
      return lines;
    }

    const sen = rmToSen(amount);
    if (!Number.isFinite(sen) || sen < 1) return "Enter a valid amount (RM).";

    switch (type) {
      case "transfer":
        if (toEnvelopeId === envelopeId) return "Choose two different envelopes.";
        return [
          { budget_envelope_id: envelopeId, amount_sen: -sen },
          { budget_envelope_id: toEnvelopeId, amount_sen: sen },
        ];
      case "director_paid_expense":
        return [
          { budget_envelope_id: envelopeId, amount_sen: sen },
          { budget_envelope_id: envelopeId, amount_sen: -sen },
        ];
      default:
        return [{ budget_envelope_id: envelopeId, amount_sen: -sen }];
    }
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);

    const lines = buildLines();
    if (typeof lines === "string") {
      setError(lines);
      return;
    }
    if (!description.trim()) {
      setError("Enter a description.");
      return;
    }

    setSubmitting(true);
    try {
      await recordPosting({
        type,
        transaction_date: transactionDate,
        description: description.trim(),
        lines,
        counterparty: needsDirector ? counterparty : undefined,
        fund_type: type === "funding" ? fundType : undefined,
        expense_category: needsCategory ? expenseCategory : undefined,
        campaign_id: taggedCampaign?.id,
        reference_no: referenceNo.trim() || undefined,
        receipt,
        idempotency_key: formKey,
        duplicate_reason: duplicate ? duplicateReason.trim() || undefined : undefined,
      });
      setAmount("");
      setSplits({});
      setDescription("");
      setReferenceNo("");
      setReceipt(null);
      setCampaignId(0);
      setDuplicate(null);
      setDuplicateReason("");
      setFormKey(crypto.randomUUID());
      notify.success("Posting recorded");
      await onRecorded();
    } catch (err) {
      const alike = fieldError(err, "duplicate_reason");
      // The saved record is named; what is typed now is a new payment.
      if (fieldError(err, "idempotency_key")) setFormKey(crypto.randomUUID());
      if (alike) setDuplicate(alike);
      else notify.stickyError("Posting failed", err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  const envelopeSelect = (id: string, value: number, onChange: (v: number) => void, envelopes: BudgetEnvelope[] = active) => (
    <OptionSelect
      id={id}
      className="w-full"
      value={String(value)}
      onChange={(v) => onChange(Number(v))}
      options={envelopes.map((env) => ({ value: String(env.id), label: `${env.name} (${formatRm(env.balance_sen)})` }))}
    />
  );

  return (
    <form onSubmit={handleSubmit} className="mb-6 space-y-3 rounded-lg border border-border bg-surface p-4 shadow-xs">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <Label htmlFor="posting_type">What happened?</Label>
          <OptionSelect id="posting_type" className="w-full" value={type} onChange={(v) => setType(v as PostingType)} options={index.posting_types} />
          <span className="mt-1 block text-theme-xs text-ink-muted">{HINTS[type]}</span>
        </div>

        {needsDirector && (
          <div>
            <Label htmlFor="posting_counterparty">{type === "distribution" ? "Paid to" : "Director"}</Label>
            <OptionSelect id="posting_counterparty" className="w-full" value={counterparty} onChange={setCounterparty} options={index.directors} placeholder="Select a director" />
            {type === "repayment" && owed !== undefined && (
              <span className="mt-1 block text-theme-xs text-ink-muted">The company owes them {formatRm(owed)}.</span>
            )}
          </div>
        )}

        {type === "funding" && (
          <div>
            <Label htmlFor="posting_fund_type">Kind of money</Label>
            <OptionSelect id="posting_fund_type" className="w-full" value={fundType} onChange={setFundType} options={index.fund_types} />
          </div>
        )}

        {needsCategory && (
          <div>
            <Label htmlFor="posting_category">Expense category</Label>
            <OptionSelect id="posting_category" className="w-full" value={expenseCategory} onChange={setExpenseCategory} options={index.expense_categories} placeholder="Select a category" />
          </div>
        )}

        {canTagCampaign && (
          <div>
            <Label htmlFor="posting_campaign">KOL campaign</Label>
            <OptionSelect
              id="posting_campaign"
              className="w-full"
              value={String(campaignId)}
              onChange={(v) => setCampaignId(Number(v))}
              options={[{ value: "0", label: "Not a KOL fee" }, ...index.campaigns.map((c) => ({ value: String(c.id), label: `${c.name} (${termsLabel(c.terms)})` }))]}
            />
            {taggedCampaign && (
              <span className="mt-1 block text-theme-xs text-ink-muted">
                {campaignPreview
                  ? `${balanceText(campaignPreview.balance_before_sen)} now → ${balanceText(campaignPreview.balance_after_sen)} after${campaignPreview.covers_until ? `, covers to ${monthLabel(campaignPreview.covers_until)}${(taggedCampaign.terms?.revenue_share_bp ?? 0) > 0 ? " by the fixed fee (a share is known only when the month closes)" : ""}` : ""}.`
                  : `${balanceText(taggedCampaign.balance_sen)} now. Expensed by its fee schedule, not by this date.`}
              </span>
            )}
          </div>
        )}

        {isSplit ? (
          <div className="space-y-2 sm:col-span-2">
            <p className="text-theme-xs font-medium text-ink-muted">Split across envelopes (RM)</p>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              {active.map((env) => (
                <div key={env.id}>
                  <Label htmlFor={`split_${env.id}`}>{env.name}</Label>
                  <Input
                    id={`split_${env.id}`}
                    value={splits[env.id] ?? ""}
                    onChange={(e) => setSplits((cur) => ({ ...cur, [env.id]: e.target.value }))}
                    placeholder="0.00"
                  />
                </div>
              ))}
            </div>
            <p className="text-theme-xs text-ink-muted">
              {type === "funding" ? "Total received" : "Total repaid (the exact amount on the bank statement)"}: <span className="font-medium tabular-nums">{formatRm(splitTotal)}</span>
            </p>
          </div>
        ) : (
          <>
            <div>
              <Label htmlFor="posting_envelope">{type === "transfer" ? "From envelope" : "Envelope"}</Label>
              {envelopeSelect("posting_envelope", envelopeId, setEnvelopeId)}
            </div>
            {type === "transfer" && (
              <div>
                <Label htmlFor="posting_to_envelope">To envelope</Label>
                {envelopeSelect("posting_to_envelope", toEnvelopeId, setToEnvelopeId)}
              </div>
            )}
            <div>
              <Label htmlFor="posting_amount">Amount (RM)</Label>
              <Input id="posting_amount" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder="50.00" required />
            </div>
          </>
        )}

        <div>
          <Label htmlFor="posting_date">Date the money moved</Label>
          <Input id="posting_date" type="date" value={transactionDate} onChange={(e) => setTransactionDate(e.target.value)} max={todayInKL()} required />
        </div>
        <div className="sm:col-span-2">
          <Label htmlFor="posting_description">Description</Label>
          <Input id="posting_description" value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Tune Talk customer-service number" required />
        </div>
        <div>
          <Label htmlFor="posting_reference">Reference number</Label>
          <Input id="posting_reference" value={referenceNo} onChange={(e) => setReferenceNo(e.target.value)} placeholder="Optional — invoice/bank reference" />
        </div>
        <div>
          <Label htmlFor="posting_receipt">Receipt</Label>
          <input
            id="posting_receipt"
            type="file"
            accept=".jpg,.jpeg,.png,.pdf"
            onChange={(e) => setReceipt(e.target.files?.[0] ?? null)}
            className="block w-full text-theme-sm text-ink-muted file:mr-3 file:rounded-md file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-theme-xs file:font-medium file:text-ink"
          />
        </div>
      </div>
      {duplicate && <DuplicateReason id="posting_duplicate_reason" message={duplicate} value={duplicateReason} onChange={setDuplicateReason} />}
      <div className="flex justify-end">
        <Button type="submit" size="small" disabled={submitting}>{submitting ? "Recording…" : "Record"}</Button>
      </div>
    </form>
  );
}

function balanceText(sen: number): string {
  if (sen === 0) return "Settled";
  return sen > 0 ? `Prepaid ${formatRm(sen)}` : `Owed ${formatRm(-sen)}`;
}

function monthLabel(yearMonth: string): string {
  const [y, m] = yearMonth.split("-").map(Number);
  return new Date(y, m - 1, 1).toLocaleString("en-GB", { month: "short", year: "numeric" });
}
