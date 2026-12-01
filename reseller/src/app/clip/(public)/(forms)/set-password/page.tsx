"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import { isLocale } from "@/lib/clip/i18n";
import { ErrorNote, Panel } from "@/components/composites";
import { Field } from "@/components/storefront/shared";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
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

  if (link === null) return <p className="text-sm text-ink-muted">{t.common.loading}</p>;

  return (
    <div className="mx-auto max-w-sm space-y-5">
      <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{t.setPassword.title}</h1>
      {link === "invalid" && <ErrorNote message={t.setPassword.invalidLink} />}
      {error && <ErrorNote message={error} />}
      {done ? (
        <Panel>
          <div className="space-y-4 p-5 text-sm text-ink-muted">
            <p>{t.setPassword.done}</p>
            <Link href="/login" className="text-cyan-700 underline underline-offset-2">
              {t.nav.login}
            </Link>
          </div>
        </Panel>
      ) : (
        link !== "invalid" && (
          <form onSubmit={submit}>
            <Panel>
              <div className="space-y-4 p-5">
                <p className="text-sm text-ink-muted">{link.email}</p>
                <Field label={t.setPassword.password}>
                  <Input type="password" value={password} onChange={(e) => setPasswordValue(e.target.value)} autoComplete="new-password" required />
                </Field>
                <Field label={t.setPassword.confirm}>
                  <Input type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="new-password" required />
                </Field>
                <Button type="submit" disabled={submitting} className="w-full">
                  {t.setPassword.submit}
                </Button>
              </div>
            </Panel>
          </form>
        )
      )}
    </div>
  );
}
