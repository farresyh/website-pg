"use client";

import { useState } from "react";
import { useClip } from "@/components/clip/ClipLocale";
import { ErrorNote, Panel } from "@/components/composites";
import { Field } from "@/components/storefront/shared";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { forgotPassword } from "@/lib/clip/api";

/** ADR-148 (PekanClip): asks for a set-password link. The answer is the same for any email. */
export default function ClipForgotPasswordPage() {
  const { t } = useClip();
  const [email, setEmail] = useState("");
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await forgotPassword(email);
      setSent(true);
    } catch {
      setError(t.common.networkError);
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="mx-auto max-w-sm space-y-5">
      <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{t.forgot.title}</h1>
      {error && <ErrorNote message={error} />}
      <Panel>
        {sent ? (
          <p className="p-5 text-sm text-ink-muted">{t.forgot.sent}</p>
        ) : (
          <form onSubmit={submit} className="space-y-4 p-5">
            <p className="text-sm text-ink-muted">{t.forgot.lead}</p>
            <Field label={t.login.email}>
              <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} autoComplete="email" required />
            </Field>
            <Button type="submit" disabled={submitting || !email} className="w-full">
              {t.forgot.submit}
            </Button>
          </form>
        )}
      </Panel>
    </div>
  );
}
