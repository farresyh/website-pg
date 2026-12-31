"use client";

/**
 * ADR-151 decision 14 — Middleware → Tracking. Each owned brand's
 * server-side purchase secrets (GA4 Measurement Protocol, Meta Conversions
 * API, TikTok Events API). The public pixel IDs stay in Admin → SEO; a
 * vendor sends only when both its ID and its secret are set. Secrets are
 * write-only: the screen shows whether one is set and its last four
 * characters. The Clarity project ID (owned brands only, decision 15) is set
 * here too. Saving asks for an MFA step-up.
 */

import React, { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import Modal from "@/components/common/Modal";
import { notify } from "@/components/ui/toast";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import {
  TRACKING_SECRET_FIELDS,
  listTrackingBrands,
  updateTrackingSecrets,
  type TrackingBrand,
  type TrackingSecretKey,
  type TrackingUpdate,
} from "@/lib/tracking-credentials";

function vendorState(brand: TrackingBrand, field: (typeof TRACKING_SECRET_FIELDS)[number]) {
  const secret = brand.secrets[field.key];
  const pixel = brand.pixel_ids[field.pixel];
  if (secret.set && pixel) return { severity: "success" as const, text: `Sending (…${secret.last4})` };
  if (secret.set) return { severity: "warn" as const, text: "Secret set, pixel ID missing in SEO" };
  return { severity: "secondary" as const, text: "Browser only" };
}

export default function TrackingPage() {
  const session = useClientSession();
  const [brands, setBrands] = useState<TrackingBrand[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [editing, setEditing] = useState<TrackingBrand | null>(null);
  const [values, setValues] = useState<Partial<Record<TrackingSecretKey, string>>>({});
  const [clearing, setClearing] = useState<Set<TrackingSecretKey>>(new Set());
  const [clarityId, setClarityId] = useState("");
  const [sendContact, setSendContact] = useState(false);
  const [saving, setSaving] = useState(false);

  const refresh = useCallback(() => {
    listTrackingBrands()
      .then(setBrands)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load tracking settings."));
  }, []);

  useEffect(() => {
    if (session) refresh();
  }, [session, refresh]);

  function open(brand: TrackingBrand) {
    setValues({});
    setClearing(new Set());
    setClarityId(brand.clarity_project_id ?? "");
    setSendContact(brand.send_hashed_contact);
    setEditing(brand);
  }

  async function save() {
    if (!editing) return;
    const body: TrackingUpdate = {};
    if (sendContact !== editing.send_hashed_contact) body.send_hashed_contact = sendContact;
    if (clarityId.trim() !== (editing.clarity_project_id ?? "")) body.clarity_project_id = clarityId.trim();
    for (const field of TRACKING_SECRET_FIELDS) {
      if (clearing.has(field.key)) body[field.key] = "";
      else if (values[field.key]?.trim()) body[field.key] = values[field.key]!.trim();
    }
    setSaving(true);
    try {
      await updateTrackingSecrets(editing.affiliate_id, body);
      setEditing(null);
      refresh();
      notify.success("Tracking secrets saved", "The storefront picks the change up within a minute.");
    } catch (err) {
      notify.error("Could not save", err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-page-title font-semibold text-ink">Tracking</h1>
        <p className="mt-1 max-w-3xl text-sm text-ink-muted">
          Server-side purchase events for our own brands (ADR-151). A vendor sends from the server only when its pixel
          ID (Admin → SEO) and its secret here are both set; otherwise the browser sends alone. Affiliates are always
          browser only.
        </p>
      </div>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {brands === null && !error && <p className="text-sm text-ink-muted">Loading…</p>}

      <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
        {brands?.map((brand) => (
          <div key={brand.affiliate_id} className="rounded-lg border border-border bg-surface p-5">
            <div className="mb-3 flex items-start justify-between gap-3">
              <p className="text-section-title font-semibold text-ink">{brand.brand_name}</p>
              <Tag severity={brand.last_24h.failed > 0 ? "danger" : "secondary"}>
                24h: {brand.last_24h.sent} sent · {brand.last_24h.failed} failed
              </Tag>
            </div>
            <dl className="mb-4 space-y-2 text-theme-sm">
              {TRACKING_SECRET_FIELDS.map((field) => {
                const state = vendorState(brand, field);
                return (
                  <div key={field.key} className="flex items-center justify-between gap-3">
                    <dt className="text-ink-muted">{field.label}</dt>
                    <dd>
                      <Tag severity={state.severity}>{state.text}</Tag>
                    </dd>
                  </div>
                );
              })}
              <div className="flex items-center justify-between gap-3">
                <dt className="text-ink-muted">Hashed email and phone to Meta and TikTok</dt>
                <dd>
                  <Tag severity={brand.send_hashed_contact ? "success" : "secondary"}>{brand.send_hashed_contact ? "On" : "Off"}</Tag>
                </dd>
              </div>
              <div className="flex items-center justify-between gap-3">
                <dt className="text-ink-muted">Microsoft Clarity (session recordings)</dt>
                <dd>
                  <Tag severity={brand.clarity_project_id ? "success" : "secondary"}>
                    {brand.clarity_project_id ? `Recording (${brand.clarity_project_id})` : "Off"}
                  </Tag>
                </dd>
              </div>
            </dl>
            <Button size="small" variant="outlined" onClick={() => open(brand)}>
              Edit secrets
            </Button>
          </div>
        ))}
      </div>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        title={<>{editing?.brand_name} — tracking secrets</>}
        size="lg"
        hideClose
        footer={
          <>
            <Button variant="outlined" onClick={() => setEditing(null)} disabled={saving}>
              Cancel
            </Button>
            <Button onClick={save} disabled={saving}>
              {saving ? "Saving…" : "Save"}
            </Button>
          </>
        }
      >
        <div className="space-y-5">
          {editing &&
            TRACKING_SECRET_FIELDS.map((field) => {
              const secret = editing.secrets[field.key];
              const willClear = clearing.has(field.key);
              return (
                <div key={field.key}>
                  <Label htmlFor={field.key}>{field.label}</Label>
                  <Input
                    id={field.key}
                    type="password"
                    autoComplete="off"
                    disabled={willClear}
                    placeholder={secret.set ? `Set (…${secret.last4}). Leave blank to keep it.` : "Not set"}
                    value={values[field.key] ?? ""}
                    onChange={(e) => setValues((v) => ({ ...v, [field.key]: e.target.value }))}
                    hint={field.where}
                  />
                  {secret.set && (
                    <button
                      type="button"
                      className="mt-1 text-theme-xs text-danger-ink underline"
                      onClick={() =>
                        setClearing((s) => {
                          const next = new Set(s);
                          if (next.has(field.key)) next.delete(field.key);
                          else next.add(field.key);
                          return next;
                        })
                      }
                    >
                      {willClear ? "Keep this secret" : "Remove this secret"}
                    </button>
                  )}
                </div>
              );
            })}
          <div>
            <div className="flex items-center gap-3 text-sm text-ink">
              <Switch checked={sendContact} onChange={setSendContact} ariaLabel="Send hashed email and phone to Meta and TikTok" />
              <span>Send hashed email and phone to Meta and TikTok</span>
            </div>
            <p className="mt-1 text-theme-xs text-ink-muted">
              With each Malaysian order&apos;s purchase event, for better ad matching. Turn it on only when the live Privacy
              Policy says so.
            </p>
          </div>
          <div>
            <Label htmlFor="clarity_project_id">Microsoft Clarity project ID</Label>
            <Input
              id="clarity_project_id"
              autoComplete="off"
              placeholder="Off"
              value={clarityId}
              onChange={(e) => setClarityId(e.target.value)}
              hint="clarity.microsoft.com → the project → Settings → Overview → Project ID. Empty turns recordings off."
            />
          </div>
        </div>
      </Modal>
    </div>
  );
}
