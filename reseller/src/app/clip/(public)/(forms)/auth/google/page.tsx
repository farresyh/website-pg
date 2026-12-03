"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import { useClip, writeLocaleCookie } from "@/components/clip/ClipLocale";
import { Notice } from "@/components/clip/kit";
import { ClipApiError, googleNonce, googleSession, setPendingGoogleSignup } from "@/lib/clip/api";
import { setClipSession } from "@/lib/clip/session";
import { NEXT_KEY } from "@/lib/clip/api";
import { safeNext } from "@/lib/clip/next-path";

/**
 * ADR-148 PR 7 (M5–M7): where the Google callback sends the browser, `/auth/google?code=…`. The
 * one-time code is exchanged with this tab's nonce: an existing clipper is signed in; a new email
 * goes to the sign-up form carrying its Google ticket.
 */
export default function ClipGoogleReturnPage() {
  const { t } = useClip();
  const router = useRouter();
  const [error, setError] = useState<string | null>(null);
  // The code is single use: a re-render (locale change, strict mode) must not spend it twice.
  const started = useRef(false);

  useEffect(() => {
    if (started.current) return;
    started.current = true;
    (async () => {
      const code = new URLSearchParams(window.location.search).get("code");
      const nonce = googleNonce();
      if (!code || !nonce) {
        setError(t.google.errors.google_expired);
        return;
      }
      try {
        const result = await googleSession({ action: "exchange", code, nonce });
        if ("signup" in result) {
          setPendingGoogleSignup(result.signup);
          router.replace("/signup");
          return;
        }
        setClipSession(result);
        writeLocaleCookie(result.clipper.language);
        router.replace(safeNext(window.sessionStorage.getItem(NEXT_KEY)));
        window.sessionStorage.removeItem(NEXT_KEY);
        router.refresh();
      } catch (err) {
        setError(err instanceof ClipApiError ? t.google.errors.google_expired : t.common.networkError);
      }
    })();
  }, [router, t]);

  if (!error) return <p className="text-sm text-pc-muted">{t.google.working}</p>;

  return (
    <div className="mx-auto max-w-sm space-y-4">
      <Notice tone="danger">{error}</Notice>
      <Link href="/login" className="text-sm text-pc-primary underline underline-offset-2">
        {t.common.back}
      </Link>
    </div>
  );
}
