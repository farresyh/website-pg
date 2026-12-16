"use client";

import React, { useEffect, useState } from "react";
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
import { SimpleSelect } from "@/components/ui/select";
import { Button } from "@/components/ui/button";
import type { AffiliateRow, AffiliateTier } from "@/lib/affiliates";
import { listReportRegions, type ReportRegion } from "@/lib/reports";
import { Textarea } from "@/components/ui/textarea";

export interface AffiliateFormSubmitValues {
  business_name: string;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
  markup_pct: number;
  max_markup_pct: number | null;
  notes: string | null;
  is_owned: boolean;
  membership_enabled: boolean;
  joki_enabled: boolean;
  night_market_enabled: boolean;
  regions: string[];
  tier_id: number | null;
  user_name: string;
  user_email: string;
}

interface Props {
  isOpen: boolean;
  onClose: () => void;
  onSubmit: (values: AffiliateFormSubmitValues) => Promise<void>;
  editing: AffiliateRow | null;
  tiers: AffiliateTier[];
}

function Fields({ onClose, onSubmit, editing, tiers }: Omit<Props, "isOpen">) {
  const isEditing = editing !== null;

  const [businessName, setBusinessName] = useState(editing?.business_name ?? "");
  const [contactName, setContactName] = useState(editing?.contact_name ?? "");
  const [email, setEmail] = useState(editing?.email ?? "");
  const [phone, setPhone] = useState(editing?.phone ?? "");
  const [markupPct, setMarkupPct] = useState(editing?.markup_pct ?? "0");
  const [maxMarkupPct, setMaxMarkupPct] = useState(editing?.max_markup_pct ?? "");
  const [notes, setNotes] = useState(editing?.notes ?? "");
  const [isOwned, setIsOwned] = useState(editing?.is_owned ?? false);
  const [membershipEnabled, setMembershipEnabled] = useState(editing?.membership_enabled ?? false);
  const [jokiEnabled, setJokiEnabled] = useState(editing?.joki_enabled ?? false);
  const [nightMarketEnabled, setNightMarketEnabled] = useState(editing?.night_market_enabled ?? false);
  // ADR-154 decision 2: the regions abroad come from the backend's Region enum, never a list here.
  const [regions, setRegions] = useState<string[]>(editing?.regions ?? []);
  const [abroad, setAbroad] = useState<ReportRegion[]>([]);
  useEffect(() => {
    listReportRegions()
      .then((all) => setAbroad(all.filter((r) => r.currency !== "MYR")))
      .catch(() => setAbroad([]));
  }, []);
  const [tierId, setTierId] = useState<string>("");
  const [userName, setUserName] = useState("");
  const [userEmail, setUserEmail] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [acknowledgeDisable, setAcknowledgeDisable] = useState(false);

  // ADR-080 decision 4: turning Membership off on a brand that still has
  // active members cuts them off from renewing and from member pricing
  // (their login and dashboard are gated too once their session lapses).
  // Warn + require an explicit acknowledgement; do not hard-block. Catches
  // both routes to a false save — unticking "Enable consumer Membership"
  // and unticking "Our own brand" (which forces `isOwned && membershipEnabled`).
  const activeMemberCount = editing?.active_membership_count ?? 0;
  const willDisableMembershipWithMembers =
    isEditing && (editing?.membership_enabled ?? false) && !(isOwned && membershipEnabled) && activeMemberCount > 0;

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);

    // ADR-061 2026-10-30: an owned brand prices as the platform, so it has no markup.
    const markup = isOwned ? 0 : parseFloat(markupPct);
    // The ceiling is kept as stored for an owned brand (hidden, not cleared), so selling the brand later restores it.
    const maxMarkup = maxMarkupPct.trim() === "" ? null : parseFloat(maxMarkupPct);

    if (!Number.isFinite(markup) || markup < 0) {
      setError("Enter a valid markup %.");
      return;
    }
    if (maxMarkup !== null && (!Number.isFinite(maxMarkup) || maxMarkup < markup)) {
      setError("Max markup % must be a number no lower than markup %.");
      return;
    }
    // ADR-061 2026-10-31 addendum: a blank ceiling opens no markup.
    if (maxMarkup === null && markup > 0) {
      setError("Set a max markup % first: with no ceiling the affiliate cannot add a markup.");
      return;
    }
    if (willDisableMembershipWithMembers && !acknowledgeDisable) {
      setError(`Tick the acknowledgement below — ${activeMemberCount} active member${activeMemberCount === 1 ? "" : "s"} will lose access.`);
      return;
    }

    setSubmitting(true);
    try {
      await onSubmit({
        business_name: businessName,
        contact_name: contactName || null,
        email: email || null,
        phone: phone || null,
        markup_pct: markup,
        max_markup_pct: maxMarkup,
        notes: notes || null,
        is_owned: isOwned,
        // A third-party affiliate can never carry consumer Membership
        // (ADR-061) — the backend forces this off too, this just keeps
        // the payload honest.
        membership_enabled: isOwned && membershipEnabled,
        joki_enabled: isOwned && jokiEnabled,
        night_market_enabled: isOwned && nightMarketEnabled,
        regions: isOwned ? regions : [],
        tier_id: isOwned || tierId === "" ? null : Number(tierId),
        user_name: userName,
        user_email: userEmail,
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  const tierOptions = [
    { value: "", label: "— No tier (walk-in rate) —" },
    ...tiers
      .filter((t) => t.is_active)
      .map((t) => ({ value: String(t.id), label: `${t.name} (RM${(t.monthly_fee_sen / 100).toFixed(2)}/mo, +${t.markup_percent}%)` })),
  ];

  return (
    <>
      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <Label htmlFor="business_name">Business name</Label>
            <Input id="business_name" value={businessName} onChange={(e) => setBusinessName(e.target.value)} required />
          </div>
          <div>
            <Label htmlFor="contact_name">Contact name</Label>
            <Input id="contact_name" value={contactName} onChange={(e) => setContactName(e.target.value)} />
          </div>
          <div>
            <Label htmlFor="email">Contact email</Label>
            <Input id="email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
          </div>
          <div>
            <Label htmlFor="phone">Phone</Label>
            <Input id="phone" value={phone} onChange={(e) => setPhone(e.target.value)} />
          </div>
          {isOwned ? (
            <p className="text-theme-xs text-ink-muted sm:col-span-2">
              An owned brand prices as the platform: no tier and no markup of its own, so every margin is platform profit.
            </p>
          ) : (
            <>
              <div>
                <Label htmlFor="markup_pct">Affiliate markup %</Label>
                <Input id="markup_pct" value={markupPct} onChange={(e) => setMarkupPct(e.target.value)} hint="Their own margin on top of the tier price." />
              </div>
              <div>
                <Label htmlFor="max_markup_pct">Max markup % (ceiling)</Label>
                <Input id="max_markup_pct" value={maxMarkupPct} onChange={(e) => setMaxMarkupPct(e.target.value)} hint="Blank = no markup allowed; the affiliate sells at the tier price." />
              </div>
            </>
          )}
        </div>

        <div>
          <Label htmlFor="notes">Notes</Label>
          <Textarea
            id="notes"
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            rows={2}
          />
        </div>

        <div className="rounded-lg border border-border p-4">
          <label className="flex items-center gap-2 text-theme-sm font-medium text-ink">
            <input
              type="checkbox"
              className="accent-cyan-600"
              checked={isOwned}
              onChange={(e) => {
                const next = e.target.checked;
                setIsOwned(next);
                if (next && (markupPct.trim() === "" || parseFloat(markupPct) === 0)) {
                  setMarkupPct("0");
                }
                if (!next) {
                  setMembershipEnabled(false);
                  setJokiEnabled(false);
                  setNightMarketEnabled(false);
                  setRegions([]);
                }
              }}
            />
            Our own brand
          </label>
          <p className="mt-1 text-theme-xs text-ink-muted">
            An internal storefront — its margin books as our own money, and it may run consumer Membership. Leave off for a third-party affiliate.
          </p>
          {isOwned && (
            <label className="mt-3 flex items-center gap-2 text-theme-sm text-ink">
              <input type="checkbox" className="accent-cyan-600" checked={membershipEnabled} onChange={(e) => setMembershipEnabled(e.target.checked)} />
              Enable consumer Membership on this storefront
              <span className="text-theme-xs text-ink-subtle">(also needs the global membership switch on)</span>
            </label>
          )}
          {isOwned && (
            <label className="mt-3 flex items-center gap-2 text-theme-sm text-ink">
              <input type="checkbox" className="accent-cyan-600" checked={jokiEnabled} onChange={(e) => setJokiEnabled(e.target.checked)} />
              Sell Joki on this storefront
              <span className="text-theme-xs text-ink-subtle">(also needs the Joki switch on, Admin → Joki → Settings)</span>
            </label>
          )}
          {isOwned && (
            <label className="mt-3 flex items-center gap-2 text-theme-sm text-ink">
              <input type="checkbox" className="accent-cyan-600" checked={nightMarketEnabled} onChange={(e) => setNightMarketEnabled(e.target.checked)} />
              Run Night Market on this storefront
              <span className="text-theme-xs text-ink-subtle">(also needs the Night Market switch on, Settings → Night Market)</span>
            </label>
          )}
          {isOwned && abroad.length > 0 && (
            <fieldset className="mt-3">
              <legend className="text-theme-sm text-ink">Sell abroad</legend>
              {abroad.map((r) => (
                <label key={r.region} className="mt-2 flex items-center gap-2 text-theme-sm text-ink">
                  <input
                    type="checkbox"
                    className="accent-cyan-600"
                    checked={regions.includes(r.region)}
                    onChange={(e) => setRegions((current) => (e.target.checked ? [...current, r.region] : current.filter((code) => code !== r.region)))}
                  />
                  {r.label} ({r.currency})
                  <span className="text-theme-xs text-ink-subtle">at /{r.region.toLowerCase()}</span>
                </label>
              ))}
              <p className="mt-2 text-theme-xs text-ink-muted">
                A region opens its storefront at once; it sells only while its daily rate is published. Switch it on after the lawyer has checked the region clauses in the legal pages.
              </p>
            </fieldset>
          )}
          {isOwned && !membershipEnabled && (
            <p className="mt-2 rounded-lg bg-warning-surface px-3 py-2 text-theme-xs text-warning-ink">
              Until you tick the box above, this storefront shows standard pricing only — member prices and the <code>/membership</code> section stay hidden, even with the global membership switch on (ADR-061 makes Membership a per-brand opt-in).
            </p>
          )}
          {willDisableMembershipWithMembers && (
            <div className="mt-3 rounded-lg bg-danger-surface px-3 py-2 text-theme-xs text-danger-ink">
              <p>
                <strong>{activeMemberCount} active member{activeMemberCount === 1 ? "" : "s"}</strong> {activeMemberCount === 1 ? "belongs" : "belong"} to this brand. Turning Membership off stops them renewing and removes member pricing; once their session lapses they can no longer sign in to <code>/membership</code>. Existing memberships are left to expire — there is no automatic refund. Handle any refund manually.
              </p>
              <label className="mt-2 flex items-center gap-2 font-medium">
                <input type="checkbox" className="accent-cyan-600" checked={acknowledgeDisable} onChange={(e) => setAcknowledgeDisable(e.target.checked)} />
                I understand — turn Membership off for this brand
              </label>
            </div>
          )}
        </div>

        {!isEditing && (
          <div className="rounded-lg border border-border p-4">
            <p className="mb-3 text-theme-xs font-medium text-ink-muted">
              Initial affiliate tier + first portal login (they receive a set-password invite by email).
            </p>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              {!isOwned && (
                <div className="sm:col-span-2">
                  <Label htmlFor="tier_id">Affiliate tier</Label>
                  <SimpleSelect options={tierOptions} value={tierId} onChange={setTierId} />
                </div>
              )}
              <div>
                <Label htmlFor="user_name">Portal user name</Label>
                <Input id="user_name" value={userName} onChange={(e) => setUserName(e.target.value)} required />
              </div>
              <div>
                <Label htmlFor="user_email">Portal user email</Label>
                <Input id="user_email" type="email" value={userEmail} onChange={(e) => setUserEmail(e.target.value)} required />
              </div>
            </div>
          </div>
        )}

        <div className="flex items-center justify-end gap-3 pt-2">
          <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
            Cancel
          </Button>
          <Button type="submit" disabled={submitting}>
            {submitting ? "Saving…" : isEditing ? "Save Changes" : "Create Affiliate"}
          </Button>
        </div>
      </form>
    </>
  );
}

export default function AffiliateFormModal({ isOpen, onClose, onSubmit, editing, tiers }: Props) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-2xl">
            <DialogHeader>
              <DialogTitle>{editing !== null ? `Edit ${editing.business_name}` : "Add Affiliate"}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && (
                <Fields
                  key={editing?.id ?? "new"}
                  onClose={onClose}
                  onSubmit={onSubmit}
                  editing={editing}
                  tiers={tiers}
                />
              )}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
