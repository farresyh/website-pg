"use client";

import { useEffect, useState } from "react";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { getProfile, updateBankDetails, updateContact, type AffiliateProfile } from "@/lib/portal";
import { InactiveNotice } from "@/components/storefront/shared";
import { getResellerProfile, type ResellerProfile } from "@/lib/reseller-portal";
import { PageHeader, Panel, ErrorNote, StatusTag } from "@/components/composites";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";

export default function ProfilePage() {
  const session = useClientSession();
  const ownerType = session?.owner_type ?? "affiliate";

  return ownerType === "reseller" ? <ResellerProfileView /> : <AffiliateProfileView />;
}

/**
 * ADR-072 decision 5 / PR-G: a Reseller (wallet) portal account's
 * Profile screen is view-only — its business details are
 * admin-curated (`/admin/resellers`), no existing precedent to mirror
 * for self-service edit here (unlike Affiliate's payout-details form).
 */
function ResellerProfileView() {
  const [profile, setProfile] = useState<ResellerProfile | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;

    let cancelled = false;
    getResellerProfile(session.token)
      .then((result) => {
        if (!cancelled) setProfile(result);
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err instanceof ApiError ? err.message : "Could not load your profile.");
        }
      });

    return () => {
      cancelled = true;
    };
  }, []);

  return (
    <div>
      <PageHeader
        title="Profile"
        subtitle="Your account details. Managed by the platform — contact support to make changes."
      />

      {error && <ErrorNote message={error} />}
      {!profile && !error && (
        <p className="text-sm text-ink-subtle">Loading…</p>
      )}

      {profile && (
        <Panel title="Account">
          <div className="divide-y divide-border">
            <Row label="Business name" value={profile.business_name} />
            <Row label="Contact name" value={profile.contact_name ?? "—"} />
            <Row label="Email" value={profile.email ?? "—"} />
            <Row label="Phone" value={profile.phone ?? "—"} />
            <Row label="Tier" value={profile.tier_name ?? "—"} />
            <Row
              label="Status"
              value={
                <StatusTag severity={profile.is_active ? "success" : "danger"}>
                  {profile.is_active ? "Active" : "Deactivated"}
                </StatusTag>
              }
            />
          </div>
        </Panel>
      )}
    </div>
  );
}

function AffiliateProfileView() {
  const [profile, setProfile] = useState<AffiliateProfile | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;

    let cancelled = false;
    getProfile(session.token)
      .then((result) => {
        if (!cancelled) setProfile(result);
      })
      .catch((err: unknown) => {
        if (!cancelled) setError(err instanceof ApiError ? err.message : "Could not load your profile.");
      });

    return () => {
      cancelled = true;
    };
  }, []);

  return (
    <div>
      <PageHeader
        title="Profile"
        subtitle="Your contact and payout details. Store name and login email are managed by the platform."
      />

      {error && <ErrorNote message={error} />}
      {!profile && !error && (
        <p className="text-sm text-ink-subtle">Loading…</p>
      )}

      {profile && (
        <div className="grid items-start gap-6 lg:grid-cols-2">
          <div className="space-y-6">
            <Panel title="Company">
              <div className="divide-y divide-border">
                <Row label="Business name" value={profile.business_name} />
                <Row label="Login email" value={profile.email ?? "—"} />
              </div>
            </Panel>
            <Panel title="Contact">
              <ContactForm profile={profile} onSaved={setProfile} />
            </Panel>
          </div>

          <Panel title="Payout bank account">
            <BankForm profile={profile} onSaved={setProfile} />
          </Panel>
        </div>
      )}
    </div>
  );
}

interface FormProps {
  profile: AffiliateProfile;
  onSaved: (profile: AffiliateProfile) => void;
}

function ContactForm({ profile, onSaved }: FormProps) {
  const [form, setForm] = useState({ contact_name: profile.contact_name ?? "", phone: profile.phone ?? "" });
  const [saving, setSaving] = useState(false);

  async function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const session = getClientSession();
    if (!session) return;

    setSaving(true);
    try {
      onSaved(await updateContact(session.token, form));
      notify.success("Contact details saved");
    } catch (err) {
      notify.error("Could not save your contact details", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} className="p-5">
      {!profile.writable && <InactiveNotice />}
      <fieldset disabled={!profile.writable} className="space-y-4">
        <Field label="Contact name">
          <Input value={form.contact_name} onChange={(e) => setForm({ ...form, contact_name: e.target.value })} />
        </Field>
        <Field label="Contact phone">
          <Input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
        </Field>
        <Button type="submit" disabled={saving}>
          {saving ? "Saving…" : "Save contact"}
        </Button>
      </fieldset>
    </form>
  );
}

/**
 * ADR-159 2026-12-29 addendum: every change takes a code sent to the login's
 * email, and an admin impersonating the login cannot make one. The API enforces
 * both; this only says so first.
 */
function BankForm({ profile, onSaved }: FormProps) {
  const session = useClientSession();
  const impersonating = session?.impersonating ?? false;
  const [form, setForm] = useState({
    bank_name: profile.bank_name ?? "",
    bank_account_no: profile.bank_account_no ?? "",
    bank_account_holder: profile.bank_account_holder ?? "",
  });
  const [saving, setSaving] = useState(false);

  const filled = Object.values(form).every((value) => value.trim() !== "");
  const changed =
    form.bank_name !== (profile.bank_name ?? "") ||
    form.bank_account_no !== (profile.bank_account_no ?? "") ||
    form.bank_account_holder !== (profile.bank_account_holder ?? "");

  async function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!session) return;

    setSaving(true);
    try {
      onSaved(await updateBankDetails(session.token, form));
      notify.success("Bank account saved");
    } catch (err) {
      notify.error("Your bank account was not changed", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} className="p-5">
      {!profile.writable && <InactiveNotice />}
      <p className="mb-4 text-theme-sm text-ink-muted">
        {impersonating
          ? "Only the affiliate can change this, from their own sign-in."
          : `Your monthly payout goes to this account. To change it, enter the code we email to ${session?.email ?? "you"}.`}
      </p>
      <fieldset disabled={!profile.writable || impersonating} className="space-y-4">
        <Field label="Bank name">
          <Input value={form.bank_name} maxLength={255} onChange={(e) => setForm({ ...form, bank_name: e.target.value })} />
        </Field>
        <Field label="Account number">
          <Input value={form.bank_account_no} maxLength={100} onChange={(e) => setForm({ ...form, bank_account_no: e.target.value })} />
        </Field>
        <Field label="Account holder">
          <Input value={form.bank_account_holder} maxLength={255} onChange={(e) => setForm({ ...form, bank_account_holder: e.target.value })} />
        </Field>
        {!impersonating && (
          <Button type="submit" disabled={saving || !changed || !filled}>
            {saving ? "Saving…" : "Save bank account"}
          </Button>
        )}
      </fieldset>
    </form>
  );
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex justify-between gap-6 px-5 py-3 text-theme-sm">
      <span className="text-ink-subtle">{label}</span>
      <span className="text-right font-medium text-ink">
        {value}
      </span>
    </div>
  );
}

function Field({
  label,
  children,
}: {
  label: string;
  children: React.ReactNode;
}) {
  return (
    <label className="block space-y-1.5">
      <span className="text-theme-sm font-medium text-ink-muted">
        {label}
      </span>
      {children}
    </label>
  );
}
