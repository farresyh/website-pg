"use client";

import React, { useRef, useState } from "react";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogHeaderActions,
  DialogClose,
  DialogTitle,
  DialogContent,
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { addMonthsToDateString, todayInKL } from "@/lib/date-range";
import { SimpleSelect } from "@/components/ui/select";
import { PhoneInput } from "@/components/ui/phone-input";
import { emptyPhone, type Phone } from "@/lib/phone";
import type { CreateVoucherValues, MarketingVoucherSettings } from "@/lib/vouchers";

/** ADR-060 PR-4d: the storefront brands a voucher can be scoped to. */
export interface VoucherBrandOption {
  id: number;
  business_name: string;
  is_primary: boolean;
}

interface CreateVoucherModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSubmit: (values: CreateVoucherValues) => Promise<void>;
  /** ADR-153 decision 3: our own brands only. */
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
        customer_email: customerEmail,
        customer_phone: customerPhone.number.trim() || null,
        customer_phone_country: customerPhone.country,
        amount: amountSen,
        reason,
        expires_at: expiresAt,
        idempotency_key: idempotencyKeyRef.current!,
        affiliate_id: Number(affiliateId),
        campaign_id: campaignId ? Number(campaignId) : null,
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  const envelopeName = marketing?.envelopes.find((e) => e.id === marketing.envelope_id)?.name;
  const campaigns = (marketing?.campaigns ?? []).filter((c) => String(c.affiliate_id) === affiliateId);

  return (
    <>
      <p className="mb-5 text-sm text-ink-muted">
        Marketing voucher, charged to {envelopeName ?? "the marketing voucher envelope"} when created. Its unspent part goes
        back there when it expires or is revoked. Vouchers above the maker-checker threshold require a Super Admin.
      </p>
      {marketing && marketing.envelope_id === null && (
        <p className="mb-4 rounded-lg bg-warning-surface px-3 py-2 text-sm text-warning-ink">
          No envelope is set for marketing vouchers yet. A Super Admin sets it under Marketing voucher settings on this page.
        </p>
      )}

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {error}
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

export default function CreateVoucherModal({ isOpen, onClose, onSubmit, brands, marketing }: CreateVoucherModalProps) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-md">
            <DialogHeader>
              <DialogTitle>Create Voucher</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && <CreateVoucherFields onClose={onClose} onSubmit={onSubmit} brands={brands} marketing={marketing} />}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
