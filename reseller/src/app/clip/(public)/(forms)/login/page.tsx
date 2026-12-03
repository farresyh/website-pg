"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import { Button, Card, Field, INPUT, Notice } from "@/components/clip/kit";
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
      <h1 className="font-pc-display text-[28px] font-bold tracking-[-0.02em] text-pc-ink">{t.login.title}</h1>
      {error && <Notice tone="danger">{error}</Notice>}
      <Button type="button" variant="outline" onClick={google} className="w-full">
        {t.google.button}
      </Button>
      <p className="text-center text-xs text-pc-muted">{t.google.or}</p>
      <form onSubmit={submit}>
        <Card>
          <div className="space-y-4 p-5">
            <Field label={t.login.email}>
              <input className={INPUT} type="email" value={email} onChange={(e) => setEmail(e.target.value)} autoComplete="email" required />
            </Field>
            <Field label={t.login.password}>
              <input className={INPUT} type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" required />
            </Field>
            <Button type="submit" disabled={submitting || !email || !password} className="w-full">
              {t.login.submit}
            </Button>
          </div>
        </Card>
      </form>
      <div className="flex flex-wrap justify-between gap-2 text-sm">
        <Link href="/forgot-password" className="text-pc-primary underline underline-offset-2">
          {t.login.forgot}
        </Link>
        <span className="text-pc-muted">
          {t.login.noAccount}{" "}
          <Link href="/signup" className="text-pc-primary underline underline-offset-2">
            {t.nav.signup}
          </Link>
        </span>
      </div>
    </div>
  );
}
