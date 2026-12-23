"use client";

import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { ErrorNote, Panel } from "@/components/composites";
import NoticeBox from "@/components/application/NoticeBox";
import PayStep from "@/components/application/PayStep";
import StepHeader from "@/components/application/StepHeader";
import { scrollNext, scrollTop } from "@/lib/scroll-next";
import { Field } from "@/components/storefront/shared";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { ApiError } from "@/lib/api-client";
import {
  deleteDocument,
  DOCUMENT_LABELS,
  formatBytes,
  getStageTwo,
  MAX_FILE_BYTES,
  saveStageTwo,
  submitStageTwo,
  uploadDocument,
  type DocumentKind,
  type StageTwo,
} from "@/lib/application";

/**
 * ADR-133 decisions 7–8: stage 2, reached through the emailed link or, for a self-serve sign-up,
 * the sign-in (2026-12-23 addendum, decision 3). Answers and files are saved as they go. A
 * self-serve applicant then chooses a tier and pays (`PayStep`); an old-flow one submits, which
 * locks the application and the link stops working.
 */
const LINK_GONE = "This link has expired or was already used. If you signed up with a password, sign in again to carry on; otherwise reply to our email and we will send you a new link.";

type WizardStep = 2 | 3 | 4;

const WIZARD_TITLES: Record<WizardStep, string> = { 2: "Your details", 3: "Upload your documents", 4: "Choose your tier and pay" };

/** Where a returning applicant lands: the first step not done yet. */
function firstStep(application: StageTwo): WizardStep {
  if (application.step === "pay" || application.step === "payment_pending") return 4;
  const addressDone = Boolean(application.owner_address) && (application.applicant_type !== "company" || Boolean(application.business_address));
  return addressDone ? 3 : 2;
}

export default function StageTwoPage() {
  const { token } = useParams<{ token: string }>();
  const [application, setApplication] = useState<StageTwo | "gone" | null>(null);
  const [answers, setAnswers] = useState({ owner_address: "", business_address: "", tax_number: "" });
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [saved, setSaved] = useState(false);
  const [done, setDone] = useState<string | null>(null);
  const [wizard, setWizard] = useState<WizardStep | null>(null);
  // A returning applicant who lands on the pay step has not ticked step 3's privacy box this visit.
  const [privacyOnPay, setPrivacyOnPay] = useState(false);

  function load(next: StageTwo) {
    setApplication(next);
    setAnswers({ owner_address: next.owner_address ?? "", business_address: next.business_address ?? "", tax_number: next.tax_number ?? "" });
  }

  useEffect(() => {
    getStageTwo(token).then(
      (next) => {
        load(next);
        setWizard(firstStep(next));
        setPrivacyOnPay(firstStep(next) === 4);
      },
      () => setApplication("gone"),
    );
  }, [token]);

  function fail(err: unknown) {
    if (err instanceof ApiError && err.status === 404) {
      setApplication("gone");
    } else if (err instanceof ApiError && err.status === 422 && err.errors) {
      setFieldErrors(err.errors);
      setError(Object.values(err.errors)[0]?.[0] ?? err.message);
    } else {
      setError(err instanceof ApiError ? err.message : "Could not reach the server. Please try again.");
    }
  }

  function goTo(step: WizardStep) {
    setWizard(step);
    scrollTop();
  }

  const payload = () => ({
    owner_address: answers.owner_address.trim() || null,
    business_address: answers.business_address.trim() || null,
    tax_number: answers.tax_number.trim() || null,
  });

  async function save(): Promise<boolean> {
    setBusy("save");
    setError(null);
    setFieldErrors({});
    try {
      load(await saveStageTwo(token, payload()));
      setSaved(true);
      return true;
    } catch (err) {
      fail(err);
      return false;
    } finally {
      setBusy(null);
    }
  }

  async function upload(kind: DocumentKind, file: File | undefined) {
    if (!file) return;
    setError(null);
    if (file.size > MAX_FILE_BYTES) {
      setError("That file is larger than 10 MB. Please upload a smaller scan or photo.");
      return;
    }
    setBusy(kind);
    try {
      const next = await uploadDocument(token, kind, file);
      setApplication(next);
      if (next.required_documents.every((k) => next.documents.some((d) => d.kind === k))) scrollNext(document.getElementById("signup-privacy"));
    } catch (err) {
      fail(err);
    } finally {
      setBusy(null);
    }
  }

  async function remove(id: number) {
    setBusy(`remove-${id}`);
    setError(null);
    try {
      setApplication(await deleteDocument(token, id));
    } catch (err) {
      fail(err);
    } finally {
      setBusy(null);
    }
  }

  async function submit() {
    setBusy("submit");
    setError(null);
    setFieldErrors({});
    try {
      await saveStageTwo(token, payload());
      setDone((await submitStageTwo(token)).message);
    } catch (err) {
      fail(err);
    } finally {
      setBusy(null);
    }
  }

  if (application === null) return <p className="text-sm text-ink-muted">Loading…</p>;
  if (application === "gone") return <ErrorNote message={LINK_GONE} />;
  if (done) {
    return (
      <Panel title="Documents submitted">
        <p className="p-5 text-sm text-ink-muted">{done}</p>
      </Panel>
    );
  }

  const isCompany = application.applicant_type === "company";
  const selfServe = application.self_serve;
  const fieldError = (key: string) => fieldErrors[key]?.[0];
  const missing = application.required_documents.filter((kind) => !application.documents.some((d) => d.kind === kind));
  const expires = application.expires_at ? new Date(application.expires_at).toLocaleDateString("en-MY", { day: "numeric", month: "long", year: "numeric" }) : null;

  const detailsPanel = (
        <Panel title={selfServe ? undefined : "Your details"}>
          <div className="space-y-4 p-5">
            <p className="text-theme-xs text-ink-subtle">
              Applying as {isCompany ? "a company" : "an individual"} · {application.email}
            </p>
            <Field label="Your address">
              <Textarea value={answers.owner_address} onChange={(e) => setAnswers((a) => ({ ...a, owner_address: e.target.value }))} maxLength={500} error={Boolean(fieldError("owner_address"))} />
            </Field>
            {isCompany && (
              <Field label="Business address">
                <Textarea value={answers.business_address} onChange={(e) => setAnswers((a) => ({ ...a, business_address: e.target.value }))} maxLength={500} error={Boolean(fieldError("business_address"))} />
              </Field>
            )}
            <Field label="Tax identification number (optional)">
              <Input value={answers.tax_number} onChange={(e) => setAnswers((a) => ({ ...a, tax_number: e.target.value }))} maxLength={50} />
            </Field>
            {!selfServe && <div className="flex items-center gap-3">
              <Button type="button" severity="secondary" onClick={save} disabled={busy !== null}>
                {busy === "save" ? "Saving…" : "Save progress"}
              </Button>
              {saved && busy === null && <span className="text-theme-xs text-success-ink">Saved</span>}
            </div>}
          </div>
        </Panel>
  );
  const documentsPanel = (
        <Panel title={selfServe ? undefined : "Documents"}>
          <ul className="divide-y divide-border">
            {application.required_documents.map((kind) => {
              const files = application.documents.filter((d) => d.kind === kind);
              const limit = application.document_limits[kind];
              const canAdd = files.length < limit || limit === 1;
              const inputId = `upload-${kind}`;
              return (
                <li key={kind} className="space-y-2.5 px-5 py-4">
                  <div>
                    <p className="text-sm font-medium text-ink">{DOCUMENT_LABELS[kind].title}</p>
                    <p className="text-theme-xs text-ink-subtle">{DOCUMENT_LABELS[kind].hint} PDF, JPG or PNG, up to 10 MB.</p>
                    {fieldError(`documents.${kind}`) && <p className="mt-1 text-theme-xs text-danger-ink">{fieldError(`documents.${kind}`)}</p>}
                  </div>
                  {files.map((file) => (
                    <div key={file.id} className="flex items-center justify-between gap-3 rounded-md bg-subtle px-3 py-2 text-theme-xs">
                      <span className="min-w-0 truncate text-ink">
                        {file.original_name} <span className="text-ink-subtle">· {formatBytes(file.size_bytes)}</span>
                      </span>
                      <Button type="button" variant="text" size="small" onClick={() => remove(file.id)} disabled={busy !== null}>
                        {busy === `remove-${file.id}` ? "Removing…" : "Remove"}
                      </Button>
                    </div>
                  ))}
                  {canAdd && (
                    <div>
                      <label htmlFor={inputId} className="sr-only">
                        Upload {DOCUMENT_LABELS[kind].title}
                      </label>
                      <input
                        id={inputId}
                        type="file"
                        accept="application/pdf,image/jpeg,image/png"
                        disabled={busy !== null}
                        onChange={(e) => {
                          upload(kind, e.target.files?.[0]);
                          e.target.value = "";
                        }}
                        className="block text-theme-xs text-ink-muted file:mr-3 file:rounded-md file:border-0 file:bg-cyan-50 file:px-3 file:py-1.5 file:text-theme-xs file:font-medium file:text-cyan-ink"
                      />
                      {busy === kind && <p className="mt-1 text-theme-xs text-ink-subtle">Uploading…</p>}
                      {limit === 1 && files.length === 1 && <p className="mt-1 text-theme-xs text-ink-subtle">Uploading again replaces this file.</p>}
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        </Panel>
  );
  const privacyPanel = (
        <div id="signup-privacy" className="scroll-mt-4">
        <Panel title="Privacy">
          <div className="space-y-4 p-5">
            <NoticeBox notice={application.notice} />
            <label className="flex items-start gap-2.5 text-sm text-ink">
              <input
                type="checkbox"
                className="mt-1"
                checked={consent}
                onChange={(e) => {
                  setConsent(e.target.checked);
                  if (e.target.checked && selfServe) scrollNext(document.getElementById("signup-continue"), "center");
                }}
              />
              <span>I have read the privacy notice and agree to PekanGame using my details and documents as it describes. / Saya telah membaca notis privasi dan bersetuju.</span>
            </label>
          </div>
        </Panel>
        </div>
  );

  // 2026-12-23 addendum (founder): a self-serve sign-up is one step per screen, like RedX, not one long page.
  if (selfServe && wizard !== null) {
    const addressDone = answers.owner_address.trim() !== "" && (!isCompany || answers.business_address.trim() !== "");
    return (
      <div className="space-y-6">
        <StepHeader step={wizard} />
        <div>
          <h1 className="text-[26px] font-[650] leading-8 tracking-[-0.02em] text-ink">{WIZARD_TITLES[wizard]}</h1>
          <p className="mt-2 text-sm text-ink-muted">
            {wizard === 2 && `Where you${isCompany ? " and your business" : ""} are based. Your progress is saved as you go${expires ? `; this link works until ${expires}` : ""}.`}
            {wizard === 3 && "We use these to verify you before your account opens. PDF, JPG or PNG, up to 10 MB each."}
            {wizard === 4 && "Your tier sets your prices. Your first payment becomes your Purchase Balance, and your account opens as soon as it is paid."}
          </p>
        </div>
        {error && <ErrorNote message={error} />}
        {wizard === 2 && detailsPanel}
        {wizard === 3 && (
          <>
            {documentsPanel}
            {privacyPanel}
          </>
        )}
        {wizard === 4 && (
          <>
            {privacyOnPay && !application.pending_payment && privacyPanel}
            <PayStep token={token} application={application} privacyConsent={consent} />
          </>
        )}
        <div className="flex flex-col gap-2">
          {wizard === 2 && (
            <Button type="button" onClick={async () => (await save()) && goTo(3)} disabled={busy !== null || !addressDone} className="h-11 w-full text-sm">
              {busy === "save" ? "Saving…" : "Continue"}
            </Button>
          )}
          {wizard === 3 && (
            <Button id="signup-continue" type="button" onClick={() => goTo(4)} disabled={busy !== null || missing.length > 0 || !consent || application.step === "documents"} className="h-11 w-full text-sm">
              Continue
            </Button>
          )}
          {wizard === 2 && !addressDone && <p className="text-center text-theme-xs text-ink-subtle">Fill in your address{isCompany ? " and business address" : ""} to continue.</p>}
          {wizard === 3 && (missing.length > 0 || !consent) && (
            <p className="text-center text-theme-xs text-ink-subtle">
              {missing.length > 0 ? `Still needed: ${missing.map((k) => DOCUMENT_LABELS[k].title).join(", ")}.` : "Tick the privacy box to continue."}
            </p>
          )}
          {wizard > 2 && !application.pending_payment && (
            <button type="button" onClick={() => goTo((wizard - 1) as WizardStep)} disabled={busy !== null} className="self-center text-sm font-semibold text-cyan-ink hover:underline">
              Back
            </button>
          )}
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-[26px] font-[650] leading-8 tracking-[-0.02em] text-ink">
          Finish your application, {application.owner_name}
        </h1>
        <p className="mt-2 text-sm text-ink-muted">
          We need your address and a few documents to verify you{isCompany && application.business_name ? ` and ${application.business_name}` : ""}. Your progress is
          saved as you go{expires ? `; this link works until ${expires}` : ""}.
        </p>
      </div>

      {error && <ErrorNote message={error} />}

      {detailsPanel}
      {documentsPanel}
      {privacyPanel}

      <div className="flex flex-wrap items-center gap-3">
        <Button type="button" onClick={submit} disabled={busy !== null || !consent || missing.length > 0}>
          {busy === "submit" ? "Submitting…" : "Submit application"}
        </Button>
        {missing.length > 0 ? (
          <span className="text-theme-xs text-ink-subtle">Still needed: {missing.map((k) => DOCUMENT_LABELS[k].title).join(", ")}.</span>
        ) : (
          !consent && <span className="text-theme-xs text-ink-subtle">Tick the privacy box to submit.</span>
        )}
      </div>
      <p className="text-theme-xs text-ink-subtle">After you submit, you can no longer change your answers or documents.</p>
    </div>
  );
}
