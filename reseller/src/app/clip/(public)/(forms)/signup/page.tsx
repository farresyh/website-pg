"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import TurnstileWidget, { turnstileConfigured } from "@/components/application/TurnstileWidget";
import { ErrorNote, Panel } from "@/components/composites";
import { Field } from "@/components/storefront/shared";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ClipApiError, getSignupStatus, googleNonce, googleSession, pendingGoogleSignup, register, setPendingGoogleSignup, startGoogleSignIn, type GoogleSignup } from "@/lib/clip/api";
import { setClipSession } from "@/lib/clip/session";
import { COUNTRIES, LOCALE_LABELS, LOCALES } from "@/lib/clip/i18n";

const SELECT = "w-full rounded-lg border border-border bg-surface px-3 py-2.5 text-sm text-ink";

/**
 * ADR-148 decisions 7, 16, 19 and the 2026-12-01 addendum: sign-up asks for no password. The
 * emailed link sets it and confirms the email in one step. PR 7 (M7): after "Continue with
 * Google" for a new email, the form carries the Google ticket instead of the email; the account is
 * verified at once and signed in.
 */
export default function ClipSignupPage() {
  const { locale, t } = useClip();
  const router = useRouter();
  const [google, setGoogle] = useState<GoogleSignup | null>(null);
  const [open, setOpen] = useState<boolean | null>(null);
  const [form, setForm] = useState({ display_name: "", email: "", phone: "", country: "MY", language: locale as string, date_of_birth: "" });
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
    getSignupStatus().then((s) => setOpen(s.open), () => setOpen(false));
    (async () => {
      const pending = pendingGoogleSignup();
      if (pending) {
        setGoogle(pending);
        if (pending.display_name) setForm((f) => (f.display_name ? f : { ...f, display_name: pending.display_name ?? "" }));
      }
    })();
  }, []);

  function switchToEmail() {
    setPendingGoogleSignup(null);
    setGoogle(null);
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
        setPendingGoogleSignup(null);
        setError(t.google.errors[err.reason]);
        return;
      }
      if (err instanceof ClipApiError && err.status === 422 && err.errors) {
        setFieldErrors(err.errors);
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

  if (open === null) return <p className="text-sm text-ink-muted">{t.common.loading}</p>;
  if (!open) {
    return (
      <Panel title={t.landing.closedTitle}>
        <p className="p-5 text-sm text-ink-muted">{t.landing.closedText}</p>
      </Panel>
    );
  }
  if (sent) {
    return (
      <Panel title={t.signup.sentTitle}>
        <p className="p-5 text-sm text-ink-muted">{t.signup.sentText}</p>
      </Panel>
    );
  }

  const ready = acceptTerms && consent && token !== null && !submitting;

  return (
    <div className="mx-auto max-w-xl space-y-6">
      <div>
        <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{t.signup.title}</h1>
        <p className="mt-2 text-sm text-ink-muted">{t.signup.lead}</p>
      </div>
      {error && <ErrorNote message={error} />}
      {!google && (
        <>
          <Button type="button" variant="outlined" onClick={() => startGoogleSignIn().catch(() => setError(t.google.errors.google_failed))} className="w-full">
            {t.google.button}
          </Button>
          <p className="text-center text-theme-xs text-ink-subtle">{t.google.or}</p>
        </>
      )}
      <form onSubmit={submit} className="space-y-5" noValidate>
        <Panel>
          <div className="grid gap-4 p-5 sm:grid-cols-2">
            <Field label={t.signup.displayName}>
              <Input value={form.display_name} onChange={(e) => set("display_name", e.target.value)} maxLength={80} required error={Boolean(fieldError("display_name"))} hint={fieldError("display_name")} />
            </Field>
            {google ? (
              <Field label={t.signup.email}>
                <div className="space-y-1">
                  <p className="text-sm text-ink">
                    {t.google.signupAs} <strong className="font-semibold">{google.email}</strong>
                  </p>
                  <button type="button" onClick={switchToEmail} className="text-theme-xs text-cyan-700 underline underline-offset-2">
                    {t.google.useEmail}
                  </button>
                </div>
              </Field>
            ) : (
              <Field label={t.signup.email}>
                <Input type="email" value={form.email} onChange={(e) => set("email", e.target.value)} autoComplete="email" required error={Boolean(fieldError("email"))} hint={fieldError("email")} />
              </Field>
            )}
            <Field label={t.signup.phone}>
              <Input type="tel" value={form.phone} onChange={(e) => set("phone", e.target.value)} autoComplete="tel" placeholder="+60 12-345 6789" required error={Boolean(fieldError("phone"))} hint={fieldError("phone")} />
            </Field>
            <Field label={t.signup.dob} hint={fieldError("date_of_birth") ?? t.signup.dobHint}>
              <Input type="date" value={form.date_of_birth} onChange={(e) => set("date_of_birth", e.target.value)} required error={Boolean(fieldError("date_of_birth"))} />
            </Field>
            <Field label={t.signup.country}>
              <select className={SELECT} value={form.country} onChange={(e) => set("country", e.target.value)} aria-label={t.signup.country}>
                {COUNTRIES.map((c) => (
                  <option key={c.code} value={c.code}>
                    {c.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label={t.signup.language}>
              <select className={SELECT} value={form.language} onChange={(e) => set("language", e.target.value)} aria-label={t.signup.language}>
                {LOCALES.map((l) => (
                  <option key={l} value={l}>
                    {LOCALE_LABELS[l]}
                  </option>
                ))}
              </select>
            </Field>
          </div>
          <div className="space-y-3 border-t border-border p-5 text-sm text-ink">
            <label className="flex items-start gap-2.5">
              <input type="checkbox" className="mt-1" checked={acceptTerms} onChange={(e) => setAcceptTerms(e.target.checked)} />
              <span>
                {t.signup.acceptTerms}{" "}
                <Link href="/terms" target="_blank" className="text-cyan-700 underline underline-offset-2">
                  {t.nav.terms}
                </Link>
              </span>
            </label>
            <label className="flex items-start gap-2.5">
              <input type="checkbox" className="mt-1" checked={consent} onChange={(e) => setConsent(e.target.checked)} />
              <span>
                {t.signup.consent}{" "}
                <Link href="/privacy" target="_blank" className="text-cyan-700 underline underline-offset-2">
                  {t.nav.privacy}
                </Link>
              </span>
            </label>
          </div>
        </Panel>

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
          <ErrorNote message={t.signup.verifyUnavailable} />
        )}
        {verifyFailed && <ErrorNote message={t.signup.verifyFailed} />}

        <div className="flex flex-wrap items-center gap-3">
          <Button type="submit" disabled={!ready}>
            {submitting ? t.signup.sending : t.signup.submit}
          </Button>
          {acceptTerms && consent && token === null && turnstileConfigured && !verifyFailed && <span className="text-theme-xs text-ink-subtle">{t.signup.checking}</span>}
        </div>
      </form>
    </div>
  );
}
