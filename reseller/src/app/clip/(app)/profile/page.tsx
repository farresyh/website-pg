"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import { shortDate } from "@/components/clip/blocks";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import {
  Button,
  Card,
  Eyebrow,
  Field,
  INPUT,
  Loading,
  Mono,
  Notice,
  PageTitle,
  PhoneField,
  READONLY,
} from "@/components/clip/kit";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { ClipApiError, updateProfile } from "@/lib/clip/api";
import { COUNTRIES, fill, LOCALE_LABELS, LOCALES } from "@/lib/clip/i18n";
import { setClipSession, type ClipSession } from "@/lib/clip/session";

/**
 * ADR-148 F10, G4 (FigCraft v2 "05 Profile"): name, phone, country (MY or ID) and language are
 * editable; email and date of birth are read-only. Closing the account is by email (F9).
 */
export default function ClipProfilePage() {
  const { t } = useClip();
  const session = useClipSession();
  const rules = useClipRules();

  if (!session) return <Loading label={t.common.loading} />;
  return (
    <ProfileForm
      key={session.clipper.id}
      session={session}
      supportEmail={rules?.support_email ?? null}
    />
  );
}

function ProfileForm({
  session,
  supportEmail,
}: {
  session: ClipSession;
  supportEmail: string | null;
}) {
  const { locale, t } = useClip();
  const p = t.site.profile;
  const router = useRouter();
  const clipper = session.clipper;
  const [form, setForm] = useState({
    display_name: clipper.display_name,
    // International (+…) from the API, so it reads the same whichever country is shown.
    phone: clipper.phone ?? "",
    phone_country: clipper.country,
    country: clipper.country,
    language: clipper.language,
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState(false);
  const set = (key: keyof typeof form, value: string) =>
    setForm((f) => ({ ...f, [key]: value }));

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setErrors({});
    setSaved(false);
    try {
      const { clipper: next } = await updateProfile(session.token, form);
      setClipSession({ token: session.token, clipper: next });
      setSaved(true);
      if (next.language !== clipper.language) {
        writeLocaleCookie(next.language);
        router.refresh();
      }
    } catch (err) {
      setErrors(
        err instanceof ClipApiError && err.errors
          ? err.errors
          : { display_name: [t.common.networkError] },
      );
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-8">
      <PageTitle title={t.nav.profile} lead={p.lead} />
      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_352px]">
        <Card className="p-5 md:p-6">
          <form onSubmit={submit} className="space-y-4" noValidate>
            <h2 className="font-pc-display text-xl font-semibold">
              {p.details}
            </h2>
            {saved && <Notice tone="success">{p.saved}</Notice>}
            <div className="grid gap-4 sm:grid-cols-2">
              <Field label={p.name} error={errors.display_name?.[0]}>
                <input
                  className={INPUT}
                  value={form.display_name}
                  onChange={(e) => set("display_name", e.target.value)}
                  maxLength={80}
                  required
                />
              </Field>
              <Field label={p.phone} error={errors.phone?.[0]}>
                <PhoneField
                  value={{ country: form.phone_country, number: form.phone }}
                  onChange={(v) => setForm((f) => ({ ...f, phone: v.number, phone_country: v.country }))}
                  invalid={Boolean(errors.phone?.[0])}
                  countryLabel={t.signup.phoneCountry}
                />
              </Field>
              <Field label={t.dashboard.country} error={errors.country?.[0]}>
                <select
                  className={INPUT}
                  value={form.country}
                  onChange={(e) => set("country", e.target.value)}
                >
                  {COUNTRIES.map((c) => (
                    <option key={c.code} value={c.code}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>
              <Field label={t.dashboard.language} error={errors.language?.[0]}>
                <select
                  className={INPUT}
                  value={form.language}
                  onChange={(e) => set("language", e.target.value)}
                >
                  {LOCALES.map((l) => (
                    <option key={l} value={l}>
                      {LOCALE_LABELS[l]}
                    </option>
                  ))}
                </select>
              </Field>
              <Field label={t.dashboard.email} hint={p.readOnly}>
                <input className={`${INPUT} ${READONLY}`} value={clipper.email} readOnly />
              </Field>
              <Field label={p.dob} hint={p.readOnly}>
                <input
                  className={`${INPUT} ${READONLY}`}
                  value={clipper.date_of_birth ?? ""}
                  readOnly
                />
              </Field>
            </div>
            <Button type="submit" variant="primary" disabled={busy}>
              {p.save}
            </Button>
          </form>
        </Card>
        <Card className="h-fit space-y-4 p-5 md:p-6">
          <h2 className="font-pc-display text-xl font-semibold">
            {t.site.shell.account}
          </h2>
          <div>
            <Eyebrow>{p.joined}</Eyebrow>
            <Mono>{shortDate(clipper.joined_at, locale)}</Mono>
          </div>
          <div>
            <Eyebrow>{p.signIn}</Eyebrow>
            <p className="font-semibold">
              {clipper.sign_in_method === "google" ? p.google : p.password}
            </p>
          </div>
          {supportEmail && (
            <p className="border-t-2 border-pc-outline-variant pt-4 text-sm text-pc-muted">
              {fill(p.close, { email: supportEmail })}
            </p>
          )}
        </Card>
      </div>
    </div>
  );
}
