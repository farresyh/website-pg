"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import { Button, Card, Field, INPUT, Notice } from "@/components/clip/kit";
import { isLocale } from "@/lib/clip/i18n";
import { ClipApiError, setPassword } from "@/lib/clip/api";

/**
 * ADR-148 2026-12-01 addendum: the emailed link `/set-password?token=…&email=…`. Setting the
 * password is what confirms the email; the same page serves a later reset.
 */
export default function ClipSetPasswordPage() {
  const { locale, t } = useClip();
  const router = useRouter();
  const [link, setLink] = useState<{ token: string; email: string } | "invalid" | null>(null);
  const [password, setPasswordValue] = useState("");
  const [confirm, setConfirm] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [done, setDone] = useState(false);

  useEffect(() => {
    (async () => {
      const params = new URLSearchParams(window.location.search);
      const token = params.get("token");
      const email = params.get("email");
      setLink(token && email ? { token, email } : "invalid");
      // The emailed link carries the clipper's language; the site default is Malay.
      const lang = params.get("lang");
      if (isLocale(lang) && lang !== locale) {
        writeLocaleCookie(lang);
        router.refresh();
      }
    })();
  }, [locale, router]);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!link || link === "invalid") return;
    setError(null);
    if (password.length < 8) return setError(t.setPassword.tooShort);
    if (password !== confirm) return setError(t.setPassword.mismatch);
    setSubmitting(true);
    try {
      await setPassword({ ...link, password, password_confirmation: confirm });
      setDone(true);
    } catch (err) {
      setError(err instanceof ClipApiError && err.errors?.email ? t.setPassword.invalidLink : err instanceof ClipApiError && err.errors?.password ? err.errors.password[0] : t.common.networkError);
    } finally {
      setSubmitting(false);
    }
  }

  if (link === null) return <p className="text-sm text-pc-muted">{t.common.loading}</p>;

  return (
    <div className="mx-auto max-w-sm space-y-5">
      <h1 className="font-pc-display text-[28px] font-bold tracking-[-0.02em] text-pc-ink">{t.setPassword.title}</h1>
      {link === "invalid" && <Notice tone="danger">{t.setPassword.invalidLink}</Notice>}
      {error && <Notice tone="danger">{error}</Notice>}
      {done ? (
        <Card>
          <div className="space-y-4 p-5 text-sm text-pc-muted">
            <p>{t.setPassword.done}</p>
            <Link href="/login" className="text-pc-primary underline underline-offset-2">
              {t.nav.login}
            </Link>
          </div>
        </Card>
      ) : (
        link !== "invalid" && (
          <form onSubmit={submit}>
            <Card>
              <div className="space-y-4 p-5">
                <p className="text-sm text-pc-muted">{link.email}</p>
                <Field label={t.setPassword.password}>
                  <input className={INPUT} type="password" value={password} onChange={(e) => setPasswordValue(e.target.value)} autoComplete="new-password" required />
                </Field>
                <Field label={t.setPassword.confirm}>
                  <input className={INPUT} type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="new-password" required />
                </Field>
                <Button type="submit" disabled={submitting} className="w-full">
                  {t.setPassword.submit}
                </Button>
              </div>
            </Card>
          </form>
        )
      )}
    </div>
  );
}
