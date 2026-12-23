"use client";

import { useEffect, useState } from "react";
import { ErrorNote, Panel } from "@/components/composites";
import NoticeBox from "@/components/application/NoticeBox";
import StepHeader from "@/components/application/StepHeader";
import { scrollNext } from "@/lib/scroll-next";
import TurnstileWidget, { turnstileConfigured } from "@/components/application/TurnstileWidget";
import { Field } from "@/components/storefront/shared";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api-client";
import {
  getApplicationStatus,
  submitStageOne,
  type ApplicantType,
  type ApplicationStatus,
} from "@/lib/application";

/**
 * ADR-133 decision 3 and the 2026-12-23 addendum, decision 2: the self-serve sign-up. A password
 * makes it self-serve: once the email is confirmed the applicant sends documents, chooses a tier
 * and pays; no screening. The email is confirmed by a link before the application counts.
 */
const EMPTY = {
  applicant_type: "company" as ApplicantType,
  owner_name: "",
  business_name: "",
  email: "",
  phone: "",
  experience: "",
  monthly_sales_range: "",
  main_games: "",
  order_channel: "",
  heard_from: "",
  password: "",
  password_confirmation: "",
};

export default function ApplyPage() {
  const [status, setStatus] = useState<ApplicationStatus | "error" | null>(null);
  const [form, setForm] = useState(EMPTY);
  const [consent, setConsent] = useState(false);
  const [token, setToken] = useState<string | null>(null);
  const [verifyFailed, setVerifyFailed] = useState(false);
  const [resetKey, setResetKey] = useState(0);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [sentTo, setSentTo] = useState<string | null>(null);

  useEffect(() => {
    getApplicationStatus().then(setStatus, () => setStatus("error"));
  }, []);

  const set = (key: keyof typeof EMPTY, value: string) => setForm((f) => ({ ...f, [key]: value }));
  const isCompany = form.applicant_type === "company";
  const fieldError = (key: string) => fieldErrors[key]?.[0];
  const passwordMismatch = form.password_confirmation !== "" && form.password !== form.password_confirmation;
  const passwordOk = form.password.length >= 8 && form.password === form.password_confirmation;

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!token) return;
    setSubmitting(true);
    setError(null);
    setFieldErrors({});
    try {
      await submitStageOne({
        ...form,
        business_name: isCompany ? form.business_name.trim() : form.business_name.trim() || null,
        experience: form.experience.trim() || null,
        monthly_sales_range: form.monthly_sales_range || null,
        main_games: form.main_games.trim() || null,
        order_channel: form.order_channel || null,
        heard_from: form.heard_from.trim() || null,
        consent,
        turnstile_token: token,
      });
      setSentTo(form.email.trim());
    } catch (err) {
      if (err instanceof ApiError && err.status === 422 && err.errors) {
        setFieldErrors(err.errors);
        setError(err.errors.email?.[0] ?? "Please check the highlighted fields.");
      } else if (err instanceof ApiError && err.status === 429) {
        setError("Too many attempts from your connection. Please wait a few minutes and try again.");
      } else {
        setError(err instanceof ApiError ? err.message : "Could not reach the server. Please try again.");
      }
    } finally {
      setSubmitting(false);
      setToken(null);
      setResetKey((k) => k + 1);
    }
  }

  if (status === null) return <p className="text-sm text-ink-muted">Loading…</p>;
  if (status === "error") return <ErrorNote message="The application form could not be loaded. Please try again later." />;

  if (sentTo) {
    return (
      <div className="space-y-6">
        <StepHeader step={1} />
      <Panel title="Check your email">
        <div className="space-y-3 p-5 text-sm text-ink-muted">
          <p>
            We sent a link to <b className="font-semibold text-ink">{sentTo}</b>. Open it within 24 hours to confirm your email; then
            you can send your documents.
          </p>
          <p>No email? Check your spam folder, or send the form again to get a new link.</p>
        </div>
      </Panel>
      </div>
    );
  }

  if (!status.open) {
    return (
      <Panel title="Applications are closed">
        <p className="p-5 text-sm text-ink-muted">
          We are not taking reseller applications right now. Please check back later.
        </p>
      </Panel>
    );
  }

  const ready = consent && token !== null && !submitting && passwordOk;

  return (
    <div className="space-y-6">
      <StepHeader step={1} />
      <div>
        <h1 className="text-[26px] font-[650] leading-8 tracking-[-0.02em] text-ink">Create your reseller account</h1>
        <p className="mt-2 text-sm text-ink-muted">Takes about two minutes. Next you add your details and documents, then choose a tier and pay.</p>
      </div>

      {error && <ErrorNote message={error} />}

      <form onSubmit={submit} className="space-y-6" noValidate>
        <Panel>
          <div className="space-y-4 p-5">
            <fieldset>
              <legend className="mb-1.5 text-theme-sm font-medium text-ink-muted">You are signing up as</legend>
              <div className="flex flex-wrap gap-4 text-sm text-ink">
                {(
                  [
                    ["company", "A company (registered with SSM)"],
                    ["individual", "An individual"],
                  ] as const
                ).map(([value, label]) => (
                  <label key={value} className="flex items-center gap-2">
                    <input type="radio" name="applicant_type" value={value} checked={form.applicant_type === value} onChange={() => set("applicant_type", value)} />
                    {label}
                  </label>
                ))}
              </div>
            </fieldset>
            <Field label={isCompany ? "Company name" : "Business name (optional)"} hint={fieldError("business_name") ?? (isCompany ? "As registered with SSM." : "Your shop name is fine.")}>
              <Input value={form.business_name} onChange={(e) => set("business_name", e.target.value)} autoComplete="organization" required={isCompany} error={Boolean(fieldError("business_name"))} />
            </Field>
            <Field label="Your name">
              <Input value={form.owner_name} onChange={(e) => set("owner_name", e.target.value)} autoComplete="name" required error={Boolean(fieldError("owner_name"))} hint={fieldError("owner_name")} />
            </Field>
            <Field label="Email">
              <Input type="email" value={form.email} onChange={(e) => set("email", e.target.value)} autoComplete="email" required error={Boolean(fieldError("email"))} />
            </Field>
            <Field label="WhatsApp number">
              <Input type="tel" value={form.phone} onChange={(e) => set("phone", e.target.value)} autoComplete="tel" placeholder="012 345 6789" required error={Boolean(fieldError("phone"))} hint={fieldError("phone")} />
            </Field>
            <Field label="Password" hint={fieldError("password") ?? "At least 8 characters. You sign in to the partner portal with it."}>
              <Input type="password" value={form.password} onChange={(e) => set("password", e.target.value)} autoComplete="new-password" minLength={8} required error={Boolean(fieldError("password"))} />
            </Field>
            <Field label="Confirm password">
              <Input type="password" value={form.password_confirmation} onChange={(e) => {
                  set("password_confirmation", e.target.value);
                  if (e.target.value.length >= 8 && e.target.value === form.password) scrollNext(document.getElementById("signup-privacy"));
                }} autoComplete="new-password" required error={passwordMismatch} hint={passwordMismatch ? "The passwords do not match." : undefined} />
            </Field>
          </div>
        </Panel>

        <div id="signup-privacy" className="scroll-mt-4">
        <Panel title="Privacy">
          <div className="space-y-4 p-5">
            <NoticeBox notice={status.notice} />
            <label className="flex items-start gap-2.5 text-sm text-ink">
              <input
                type="checkbox"
                className="mt-1"
                checked={consent}
                onChange={(e) => {
                  setConsent(e.target.checked);
                  if (e.target.checked) scrollNext(document.getElementById("signup-continue"), "center");
                }}
              />
              <span>I have read the privacy notice and agree to PekanGame using my details as it describes. / Saya telah membaca notis privasi dan bersetuju.</span>
            </label>
            {fieldError("consent") && <p className="text-theme-xs text-danger-ink">{fieldError("consent")}</p>}
          </div>
        </Panel>
        </div>

        {turnstileConfigured ? (
          <TurnstileWidget
            resetKey={resetKey}
            onToken={(t) => {
              setToken(t);
              if (t) setVerifyFailed(false);
            }}
            onError={() => setVerifyFailed(true)}
          />
        ) : (
          <ErrorNote message="The verification check is not available right now, so the form cannot be sent. Please try again later." />
        )}
        {verifyFailed && <ErrorNote message="The verification check could not load. Refresh the page and try again." />}

        <div className="flex flex-col gap-2">
          <Button id="signup-continue" type="submit" disabled={!ready} className="h-11 w-full text-sm">
            {submitting ? "Creating your account…" : "Continue"}
          </Button>
          {!passwordOk && <span className="text-theme-xs text-ink-subtle">Choose a password of at least 8 characters.</span>}
          {passwordOk && !consent && <span className="text-theme-xs text-ink-subtle">Tick the privacy box to continue.</span>}
          {consent && token === null && turnstileConfigured && !verifyFailed && <span className="text-theme-xs text-ink-subtle">Checking your browser…</span>}
        </div>
        <p className="text-center text-sm text-ink-muted">
          Already signed up?{" "}
          <a href={status.portal_login_url} className="font-semibold text-cyan-ink underline underline-offset-2">
            Sign in to carry on
          </a>
        </p>
      </form>
    </div>
  );
}
