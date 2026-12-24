"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { localizedPath } from "@/lib/clip/locale-path";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import { Button, Card, Field, GoogleButton, INPUT, Notice, PhoneField } from "@/components/clip/kit";
import { DobPicker } from "@/components/clip/DobPicker";
import { DEFAULT_PHONE_COUNTRY } from "@/lib/phone";
import TurnstileWidget, { turnstileConfigured } from "@/components/application/TurnstileWidget";
import { ClipApiError, getSignupStatus, googleNonce, googleSession, pendingGoogleSignup, register, setPendingGoogleSignup, startGoogleSignIn, type GoogleSignup } from "@/lib/clip/api";
import { setClipSession } from "@/lib/clip/session";
import { COUNTRIES, fill, LOCALE_LABELS, LOCALES } from "@/lib/clip/i18n";

/**
 * ADR-148 decisions 7, 16, 19 and the 2026-12-01 addendum: sign-up asks for no password. The
 * emailed link sets it and confirms the email in one step. PR 7 (M7): after "Continue with
 * Google" for a new email, the form carries the Google ticket instead of the email; the account is
 * verified at once and signed in.
 *
 * Two steps (founder, 2026-12-24): Google or an email first, then the profile and the consents. Nothing
 * is sent until the second step's submit; coming back from Google with a ticket opens it directly.
 */
export default function ClipSignupPage() {
  const { locale, t } = useClip();
  const router = useRouter();
  const [google, setGoogle] = useState<GoogleSignup | null>(null);
  const [emailChosen, setEmailChosen] = useState(false);
  const [open, setOpen] = useState<boolean | null>(null);
  // SEO/GEO addendum G3: after the launch, a closed sign-up is a pause, not "opening soon".
  const [launched, setLaunched] = useState(false);
  const [form, setForm] = useState({ display_name: "", email: "", phone: "", phone_country: DEFAULT_PHONE_COUNTRY, country: "MY", language: locale as string, date_of_birth: "" });
  const [acceptTerms, setAcceptTerms] = useState(false);
  const [consent, setConsent] = useState(false);
  const [token, setToken] = useState<string | null>(null);
  const [resetKey, setResetKey] = useState(0);
  const [verifyFailed, setVerifyFailed] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [sent, setSent] = useState(false);

  useEffect(() => {
    getSignupStatus().then(
      (s) => {
        setOpen(s.open);
        setLaunched(s.launched);
      },
      () => setOpen(false),
    );
    (async () => {
      const pending = pendingGoogleSignup();
      if (pending) {
        setGoogle(pending);
        if (pending.display_name) setForm((f) => (f.display_name ? f : { ...f, display_name: pending.display_name ?? "" }));
      }
    })();
  }, []);

  /** Back to step 1. The answers stay; the Turnstile widget leaves with step 2, so its token goes too. */
  function backToStart() {
    setPendingGoogleSignup(null);
    setGoogle(null);
    setEmailChosen(false);
    setToken(null);
  }

  function chooseEmail(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setFieldErrors({});
    setEmailChosen(true);
  }

  async function chooseGoogle() {
    setError(null);
    try {
      await startGoogleSignIn();
    } catch {
      setError(t.google.errors.google_failed);
    }
  }

  const set = (key: keyof typeof form, value: string) => setForm((f) => ({ ...f, [key]: value }));
  const fieldError = (key: string) => fieldErrors[key]?.[0];

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!token) return;
    setSubmitting(true);
    setError(null);
    setFieldErrors({});
    try {
      const answers = { ...form, accept_terms: acceptTerms, consent_cross_border: consent, turnstile_token: token };
      if (google) {
        const session = await googleSession({ action: "register", ...answers, email: undefined, google_ticket: google.ticket, nonce: googleNonce() ?? "" });
        if ("token" in session) {
          setPendingGoogleSignup(null);
          setClipSession(session);
          writeLocaleCookie(session.clipper.language);
          router.replace("/dashboard");
          router.refresh();
        }
        return;
      }
      await register(answers);
      setSent(true);
    } catch (err) {
      if (google && err instanceof ClipApiError && (err.reason === "google_expired" || err.reason === "email_in_use")) {
        backToStart();
        setError(t.google.errors[err.reason]);
        return;
      }
      if (err instanceof ClipApiError && err.status === 422 && err.errors) {
        setFieldErrors(err.errors);
        if (err.errors.email) setEmailChosen(false);
        setError(t.signup.fixFields);
      } else if (err instanceof ClipApiError && err.status === 429) {
        setError(t.signup.tooMany);
      } else if (err instanceof ClipApiError && err.reason === "signups_closed") {
        setError(t.signup.closed);
      } else if (err instanceof ClipApiError && err.reason === "turnstile_failed") {
        setError(t.signup.verifyFailed);
      } else {
        setError(t.common.networkError);
      }
    } finally {
      setSubmitting(false);
      setToken(null);
      setResetKey((k) => k + 1);
    }
  }

  if (open === null) return <p className="text-sm text-pc-muted">{t.common.loading}</p>;
  if (!open) {
    return (
      <Card>
        <h2 className="px-5 pt-5 font-pc-display text-xl font-semibold">{launched ? t.landing.signupsPaused : t.landing.closedTitle}</h2>
        <p className="p-5 text-sm text-pc-muted">{launched ? t.landing.pausedText : t.landing.closedText}</p>
      </Card>
    );
  }
  if (sent) {
    return (
      <Card>
        <h2 className="px-5 pt-5 font-pc-display text-xl font-semibold">{t.signup.sentTitle}</h2>
        <p className="p-5 text-sm text-pc-muted">{t.signup.sentText}</p>
      </Card>
    );
  }

  const heading = (n: number, title: string, lead?: string) => (
    <div>
      <p className="text-sm text-pc-muted">{fill(t.signup.step, { n })}</p>
      <h1 className="mt-1 font-pc-display text-[28px] font-bold tracking-[-0.02em] text-pc-ink">{title}</h1>
      {lead && <p className="mt-2 text-sm text-pc-muted">{lead}</p>}
    </div>
  );

  if (!google && !emailChosen) {
    return (
      <div className="mx-auto max-w-sm space-y-5">
        {heading(1, t.signup.title)}
        {error && <Notice tone="danger">{error}</Notice>}
        <GoogleButton label={t.google.button} onClick={chooseGoogle} />
        <p className="text-center text-xs text-pc-muted">{t.google.or}</p>
        <form onSubmit={chooseEmail}>
          <Card>
            <div className="space-y-4 p-5">
              <Field label={t.signup.email} error={fieldError("email")}>
                <input className={INPUT} type="email" value={form.email} onChange={(e) => set("email", e.target.value)} autoComplete="email" required aria-invalid={Boolean(fieldError("email"))} />
              </Field>
              <Button type="submit" className="w-full">
                {t.signup.continueEmail}
              </Button>
            </div>
          </Card>
        </form>
        <p className="text-sm text-pc-muted">
          {t.signup.haveAccount}{" "}
          <Link href="/login" className="text-pc-primary underline underline-offset-2">
            {t.nav.login}
          </Link>
        </p>
      </div>
    );
  }

  const ready = acceptTerms && consent && token !== null && !submitting;

  return (
    <div className="mx-auto max-w-xl space-y-6">
      {heading(2, t.signup.detailsTitle, google ? undefined : t.signup.lead)}
      {error && <Notice tone="danger">{error}</Notice>}
      <p className="text-sm text-pc-ink">
        {google ? t.google.signupAs : `${t.signup.email}:`} <strong className="font-semibold break-all">{google ? google.email : form.email}</strong>{" "}
        <button type="button" onClick={backToStart} className="text-pc-primary underline underline-offset-2">
          {google ? t.google.useEmail : t.signup.changeEmail}
        </button>
      </p>
      <form onSubmit={submit} className="space-y-5" noValidate>
        <Card>
          <div className="grid gap-4 p-5 sm:grid-cols-2">
            <Field label={t.signup.displayName} error={fieldError("display_name")}>
              <input className={INPUT} value={form.display_name} onChange={(e) => set("display_name", e.target.value)} maxLength={80} required aria-invalid={Boolean(fieldError("display_name"))} />
            </Field>
            <Field label={t.signup.phone} error={fieldError("phone")}>
              <PhoneField
                value={{ country: form.phone_country, number: form.phone }}
                onChange={(p) => setForm((f) => ({ ...f, phone: p.number, phone_country: p.country }))}
                invalid={Boolean(fieldError("phone"))}
                countryLabel={t.signup.phoneCountry}
              />
            </Field>
            <Field label={t.signup.dob} hint={t.signup.dobHint} error={fieldError("date_of_birth")}>
              <DobPicker value={form.date_of_birth} onChange={(v) => set("date_of_birth", v)} locale={locale} label={t.signup.dob} invalid={Boolean(fieldError("date_of_birth"))} />
            </Field>
            <Field label={t.signup.country} error={fieldError("country")}>
              <select className={INPUT} value={form.country} onChange={(e) => set("country", e.target.value)} aria-label={t.signup.country}>
                {COUNTRIES.map((c) => (
                  <option key={c.code} value={c.code}>
                    {c.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label={t.signup.language}>
              <select className={INPUT} value={form.language} onChange={(e) => set("language", e.target.value)} aria-label={t.signup.language}>
                {LOCALES.map((l) => (
                  <option key={l} value={l}>
                    {LOCALE_LABELS[l]}
                  </option>
                ))}
              </select>
            </Field>
          </div>
          <div className="space-y-3 border-t border-pc-ink p-5 text-sm text-pc-ink">
            <label className="flex items-start gap-2.5">
              <input type="checkbox" className="mt-1" checked={acceptTerms} onChange={(e) => setAcceptTerms(e.target.checked)} />
              <span>
                {t.signup.acceptTerms}{" "}
                <Link href={localizedPath(locale, "/terms")} target="_blank" className="text-pc-primary underline underline-offset-2">
                  {t.nav.terms}
                </Link>
              </span>
            </label>
            <label className="flex items-start gap-2.5">
              <input type="checkbox" className="mt-1" checked={consent} onChange={(e) => setConsent(e.target.checked)} />
              <span>
                {t.signup.consent}{" "}
                <Link href={localizedPath(locale, "/privacy")} target="_blank" className="text-pc-primary underline underline-offset-2">
                  {t.nav.privacy}
                </Link>
              </span>
            </label>
          </div>
        </Card>

        {turnstileConfigured ? (
          <TurnstileWidget
            resetKey={resetKey}
            onToken={(value) => {
              setToken(value);
              if (value) setVerifyFailed(false);
            }}
            onError={() => setVerifyFailed(true)}
          />
        ) : (
          <Notice tone="danger">{t.signup.verifyUnavailable}</Notice>
        )}
        {verifyFailed && <Notice tone="danger">{t.signup.verifyFailed}</Notice>}

        <div className="flex flex-wrap items-center gap-3">
          <Button type="submit" disabled={!ready}>
            {submitting ? t.signup.sending : t.signup.submit}
          </Button>
          {acceptTerms && consent && token === null && turnstileConfigured && !verifyFailed && <span className="text-xs text-pc-muted">{t.signup.checking}</span>}
        </div>
      </form>
    </div>
  );
}
