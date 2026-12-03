"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import { ErrorNote, Panel } from "@/components/composites";
import { Field } from "@/components/storefront/shared";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ClipApiError, login, startGoogleSignIn } from "@/lib/clip/api";
import { setClipSession } from "@/lib/clip/session";
import { safeNext } from "@/lib/clip/next-path";

/** ADR-148 (PekanClip): sign-in. The clipper's profile language becomes the site language. */
export default function ClipLoginPage() {
  const { t } = useClip();
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  // ADR-148 PR 7: the Google callback comes back here with an error code when it cannot sign in.
  useEffect(() => {
    (async () => {
      const code = new URLSearchParams(window.location.search).get("error");
      const errors = t.google.errors as Record<string, string>;
      if (code) setError(errors[code] ?? t.google.errors.google_failed);
    })();
  }, [t]);

  async function google() {
    setError(null);
    try {
      await startGoogleSignIn(new URLSearchParams(window.location.search).get("next"));
    } catch {
      setError(t.google.errors.google_failed);
    }
  }

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const session = await login(email, password);
      setClipSession(session);
      writeLocaleCookie(session.clipper.language);
      router.replace(safeNext(new URLSearchParams(window.location.search).get("next")));
      router.refresh();
    } catch (err) {
      setError(err instanceof ClipApiError ? err.message : t.common.networkError);
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="mx-auto max-w-sm space-y-5">
      <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{t.login.title}</h1>
      {error && <ErrorNote message={error} />}
      <Button type="button" variant="outlined" onClick={google} className="w-full">
        {t.google.button}
      </Button>
      <p className="text-center text-theme-xs text-ink-subtle">{t.google.or}</p>
      <form onSubmit={submit}>
        <Panel>
          <div className="space-y-4 p-5">
            <Field label={t.login.email}>
              <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} autoComplete="email" required />
            </Field>
            <Field label={t.login.password}>
              <Input type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" required />
            </Field>
            <Button type="submit" disabled={submitting || !email || !password} className="w-full">
              {t.login.submit}
            </Button>
          </div>
        </Panel>
      </form>
      <div className="flex flex-wrap justify-between gap-2 text-sm">
        <Link href="/forgot-password" className="text-cyan-700 underline underline-offset-2">
          {t.login.forgot}
        </Link>
        <span className="text-ink-muted">
          {t.login.noAccount}{" "}
          <Link href="/signup" className="text-cyan-700 underline underline-offset-2">
            {t.nav.signup}
          </Link>
        </span>
      </div>
    </div>
  );
}
