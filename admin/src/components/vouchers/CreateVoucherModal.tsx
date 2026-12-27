"use client";

import React, { useEffect, useRef, useState } from "react";
import Modal from "@/components/common/Modal";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { addMonthsToDateString, todayInKL } from "@/lib/date-range";
import { SimpleSelect } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { PhoneInput } from "@/components/ui/phone-input";
import { emptyPhone, type Phone } from "@/lib/phone";
import { formatRm } from "@/lib/money";
import { getAffiliateAvailable, type CreateVoucherValues, type MarketingVoucherSettings } from "@/lib/vouchers";

/** ADR-060 PR-4d: the storefront brands a voucher can be scoped to. */
export interface VoucherBrandOption {
  id: number;
  business_name: string;
  is_primary: boolean;
  /** ADR-158: on a brand that is not ours, the affiliate's balance pays. */
  is_owned: boolean;
}

interface CreateVoucherModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSubmit: (values: CreateVoucherValues) => Promise<void>;
  /** Our own brands, and for a Super Admin the affiliates' too (ADR-158). */
  brands: VoucherBrandOption[];
  marketing: MarketingVoucherSettings | null;
}

/**
 * Renders as a child of <Modal>, which unmounts while closed — same
 * fresh-mount-per-open reasoning as AdminUserFormFields / WithdrawalRequestFields.
 */
function CreateVoucherFields({ onClose, onSubmit, brands, marketing }: Omit<CreateVoucherModalProps, "isOpen">) {
  const [customerEmail, setCustomerEmail] = useState("");
  const [customerPhone, setCustomerPhone] = useState<Phone>(emptyPhone);
  const [amountRm, setAmountRm] = useState("");
  const [reason, setReason] = useState("");
  // ADR-153 decision 3: required, defaulting to the panel's expiry length.
  const [expiresAt, setExpiresAt] = useState(addMonthsToDateString(todayInKL(), marketing?.expiry_months ?? 3));
  const [campaignId, setCampaignId] = useState("");
  // Default to the primary brand (ADR-060 PR-4d decision 5).
  const [affiliateId, setAffiliateId] = useState(
    String(brands.find((b) => b.is_primary)?.id ?? brands[0]?.id ?? ""),
  );
  const [agreementNote, setAgreementNote] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // ADR-035: one key per modal open, reused across every resubmit of
  // this same attempt (double-click, timeout retry) — CreateVoucherFields
  // fully unmounts while the modal is closed (see this file's own
  // fresh-mount-per-open note), so this component's mount already *is*
  // the "modal open" event; a fresh open always gets a fresh key.
  const idempotencyKeyRef = useRef<string | null>(null);
  if (idempotencyKeyRef.current === null) {
    idempotencyKeyRef.current = crypto.randomUUID();
  }

  const brand = brands.find((b) => String(b.id) === affiliateId);
  const paidByAffiliate = brand !== undefined && !brand.is_owned;

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);

    const amountSen = Math.round(parseFloat(amountRm) * 100);
    if (!Number.isFinite(amountSen) || amountSen <= 0) {
      setError("Enter a valid amount.");
      return;
    }

    if (!affiliateId) {
      setError("Select a brand.");
      return;
    }

    setSubmitting(true);
    try {
      await onSubmit({
        ...(paidByAffiliate ? { agreement_note: agreementNote.trim() } : {}),
        customer_email: customerEmail,
        customer_phone: customerPhone.number.trim() || null,
        customer_phone_country: customerPhone.country,
        amount: amountSen,
        reason,
        expires_at: expiresAt,
        idempotency_key: idempotencyKeyRef.current!,
        affiliate_id: Number(affiliateId),
        campaign_id: !paidByAffiliate && campaignId ? Number(campaignId) : null,
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  const envelopeName = marketing?.envelopes.find((e) => e.id === marketing.envelope_id)?.name;
  const campaigns = paidByAffiliate ? [] : (marketing?.campaigns ?? []).filter((c) => String(c.affiliate_id) === affiliateId);

  return (
    <>
      <p className="mb-5 text-sm text-ink-muted">
        {paidByAffiliate
          ? `${brand.business_name} pays: the full amount leaves its balance when created. The unspent part goes back there when the voucher expires or is revoked.`
          : `Marketing voucher, charged to ${envelopeName ?? "the marketing voucher envelope"} when created. Its unspent part goes back there when it expires or is revoked. Vouchers above the maker-checker threshold require a Super Admin.`}
      </p>
      {!paidByAffiliate && marketing && marketing.envelope_id === null && (
        <p className="mb-4 rounded-lg bg-warning-surface px-3 py-2 text-sm text-warning-ink">
          No envelope is set for marketing vouchers yet. A Super Admin sets it under Marketing voucher settings on this page.
        </p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        {brands.length > 1 && (
          <div>
            <Label htmlFor="voucher_brand">Brand</Label>
            <SimpleSelect
              id="voucher_brand"
              options={brands.map((b) => ({ value: String(b.id), label: b.business_name }))}
              value={affiliateId}
              onChange={(id) => { setAffiliateId(id); setCampaignId(""); }}
            />
            <p className="mt-1 text-theme-xs text-ink-muted">
              The voucher is redeemable only on this brand&apos;s storefront.
            </p>
          </div>
        )}
        <div>
          <Label htmlFor="customer_email">Customer Email</Label>
          <Input id="customer_email" type="email" value={customerEmail} onChange={(e) => setCustomerEmail(e.target.value)} required />
        </div>
        <div>
          <Label htmlFor="customer_phone">Customer Phone (optional)</Label>
          <PhoneInput id="customer_phone" value={customerPhone} onChange={setCustomerPhone} placeholder="0123456789" />
          <p className="mt-1 text-theme-xs text-ink-muted">
            If filled, the code is sent to this number on WhatsApp and the voucher can also be used with it.
          </p>
        </div>
        <div>
          <Label htmlFor="amount">Amount (RM)</Label>
          <Input id="amount" type="text" value={amountRm} onChange={(e) => setAmountRm(e.target.value)} placeholder="0.00" required />
          {paidByAffiliate && <AvailableBalance key={brand.id} affiliateId={brand.id} />}
        </div>
        <div>
          <Label htmlFor="reason">Reason</Label>
          <Input id="reason" value={reason} onChange={(e) => setReason(e.target.value)} required />
        </div>
        <div>
          {/* ADR-024 2026-10-13 addendum: valid through the end of this Malaysia day. */}
          <Label htmlFor="expires_at">Valid until</Label>
          <Input id="expires_at" type="date" value={expiresAt} onChange={(e) => setExpiresAt(e.target.value)} min={todayInKL()} required />
        </div>
        {campaigns.length > 0 && (
          <div>
            <Label htmlFor="voucher_campaign">KOL campaign (optional)</Label>
            <SimpleSelect
              id="voucher_campaign"
              options={[{ value: "", label: "None" }, ...campaigns.map((c) => ({ value: String(c.id), label: c.name }))]}
              value={campaignId}
              onChange={setCampaignId}
            />
            <p className="mt-1 text-theme-xs text-ink-muted">
              Its cost counts in that campaign&apos;s CAC.
            </p>
          </div>
        )}

        {paidByAffiliate && (
          <div>
            <Label htmlFor="voucher_agreement">How the affiliate agreed</Label>
            <Textarea id="voucher_agreement" value={agreementNote} onChange={(e) => setAgreementNote(e.target.value)} maxLength={1000} rows={2} placeholder="WhatsApp, 9 Dec: agreed to a RM30 voucher for this customer" required />
            <p className="mt-1 text-theme-xs text-ink-muted">Its balance pays for this voucher, so keep a record. Only admins see it.</p>
          </div>
        )}

        {error && (
          <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
            {error}
          </p>
        )}
        <div className="flex items-center justify-end gap-3 pt-2">
          <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
            Cancel
          </Button>
          <Button type="submit" disabled={submitting}>
            {submitting ? "Creating…" : "Create Voucher"}
          </Button>
        </div>
      </form>
    </>
  );
}

/** ADR-158 decision 13: the server refuses more than this; it is shown so nobody has to find out by trying. */
function AvailableBalance({ affiliateId }: { affiliateId: number }) {
  const [sen, setSen] = useState<number | null>(null);

  useEffect(() => {
    let current = true;
    getAffiliateAvailable(affiliateId).then((r) => current && setSen(r.available_sen), () => {});
    return () => {
      current = false;
    };
  }, [affiliateId]);

  return sen === null ? null : (
    <p className="mt-1 text-theme-xs text-ink-muted">
      Available in the affiliate&apos;s balance: <b className="font-medium text-ink">{formatRm(sen)}</b>, after payouts, event promos and tier fees.
    </p>
  );
}

export default function CreateVoucherModal({ isOpen, onClose, onSubmit, brands, marketing }: CreateVoucherModalProps) {
  return (
    <Modal open={isOpen} onClose={onClose} title="Create Voucher">
      {isOpen && <CreateVoucherFields onClose={onClose} onSubmit={onSubmit} brands={brands} marketing={marketing} />}
    </Modal>
  );
}
