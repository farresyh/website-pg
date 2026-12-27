"use client";

/**
 * ADR-058 58a reseller-portal login. The browser calls Laravel's
 * POST /api/affiliate/login directly, so its rate limit sees the partner's
 * own IP (security review 2026-12-06); then the `/api/login` Route Handler
 * sets the optimistic-gate cookie (see lib/auth.ts). A reseller answers an
 * emailed code later, before the first order or a key change (ADR-159).
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { setClientSession } from "@/lib/session";
import { ApiError, apiFetch } from "@/lib/api-client";
import { useSupportContacts, whatsAppLink } from "@/hooks/useSupportContacts";
import { formatMalaysianPhone } from "@/lib/format";
import AuthLayout from "@/components/shell/AuthLayout";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";

interface LoginPayload {
  /** ADR-133 2026-12-23 addendum, decision 3: an unpaid self-serve sign-up gets its onboarding page, never a portal token. */
  onboarding?: true;
  onboarding_url?: string;
  token: string | null;
  affiliate_user: { id: number; owner_type: "affiliate" | "reseller"; owner_id: number; name: string; email: string };
  affiliate?: { business_name: string } | null;
  reseller?: { business_name: string } | null;
}

export default function LoginPage() {
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const support = useSupportContacts();

  useEffect(() => {
    // e.g. after `/set-password` redirects here on success (ADR-058
    // set-password addendum decision 3). Read from the query string
    // directly so the page needs no `useSearchParams` Suspense boundary;
    // async IIFE keeps clear of `react-hooks/set-state-in-effect`.
    (async () => {
      const message = new URLSearchParams(window.location.search).get("message");
      if (!message) return;
      setNotice(message);
      window.history.replaceState(null, "", window.location.pathname);
    })();
  }, []);

  async function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      const payload = await apiFetch<LoginPayload>("/api/affiliate/login", { method: "POST", token: "", body: { email, password } });
      if (payload.onboarding && payload.onboarding_url) {
        window.location.assign(payload.onboarding_url);
        return;
      }
      await fetch("/api/login", { method: "POST" });

      setClientSession({
        // ADR-159: null for a reseller, whose sign-in is now in a cookie.
        token: payload.token ?? "",
        affiliate_user_id: payload.affiliate_user.id,
        owner_type: payload.affiliate_user.owner_type,
        owner_id: payload.affiliate_user.owner_id,
        name: payload.affiliate_user.name,
        email: payload.affiliate_user.email,
        // ADR-072 decision 5 / PR-G: exactly one of these two is
        // populated depending on owner_type (never both).
        business_name: payload.affiliate?.business_name ?? payload.reseller?.business_name ?? "",
      });
      router.push("/dashboard");
    } catch (err) {
      setError(err instanceof ApiError ? (err.errors?.email?.[0] ?? err.message) : "Could not reach the server. Please try again.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <AuthLayout>
      <form onSubmit={handleSubmit} className="flex flex-col gap-4">
        <div>
          <h2 className="text-[22px] font-[650] leading-7 text-ink">Sign in</h2>
          <p className="mt-1 text-[13px] text-ink-muted">Use the email your PekanGame invite was sent to.</p>
        </div>

        {notice && <p className="rounded-md bg-success-surface px-3 py-2 text-sm text-success-ink">{notice}</p>}
        {error && (
          <p role="alert" className="rounded-md bg-danger-surface px-3 py-2 text-sm text-danger-ink">
            {error}
          </p>
        )}

        <div className="flex flex-col gap-1.5">
          <label htmlFor="email" className="text-[13px] font-semibold text-ink">
            Email
          </label>
          <Input id="email" type="email" required autoComplete="email" value={email} onChange={(event) => setEmail(event.target.value)} className="sm:min-h-11" />
        </div>
        <div className="flex flex-col gap-1.5">
          <label htmlFor="password" className="text-[13px] font-semibold text-ink">
            Password
          </label>
          <Input
            id="password"
            type="password"
            required
            autoComplete="current-password"
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            className="sm:min-h-11"
          />
        </div>
        <Button type="submit" disabled={submitting} className="h-11 w-full text-sm">
          {submitting ? "Signing in…" : "Sign in"}
        </Button>
        {/* ADR-058 2026-11-12 addendum: self-serve reset. */}
        <Link href="/forgot-password" className="text-center text-[13px] font-semibold text-cyan-ink hover:underline">
          Forgot your password?
        </Link>
        {support?.phone && (
          <p className="text-center text-xs leading-[18px] text-ink-subtle">
            No invite yet, or no reset email?{" "}
            <a href={whatsAppLink(support.phone)} target="_blank" rel="noreferrer" className="whitespace-nowrap font-semibold text-cyan-ink hover:underline">
              WhatsApp {formatMalaysianPhone(support.phone)}
            </a>
          </p>
        )}
      </form>
    </AuthLayout>
  );
}
