"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { apiFetch, ApiError, onEmailCodeRequired } from "@/lib/api-client";
import { Button } from "@/components/ui/button";
import { Dialog, DialogBackdrop, DialogContent, DialogFooter, DialogHeader, DialogPopup, DialogPortal, DialogPositioner, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import type { OwnerType } from "@/lib/onboarding";
import { getClientSession } from "@/lib/session";

const messageOf = (err: unknown) => (err instanceof ApiError ? (err.errors?.code?.[0] ?? err.message) : "Could not reach the server. Please try again.");

/** Empty for the cookie sign-in; the code belongs to the sign-in that asks for it. */
const signInToken = () => getClientSession()?.token ?? "";

/**
 * ADR-159 decision 3: asks for the emailed code whenever the API refuses a call
 * for want of one, then lets that call go again. One dialog for every screen,
 * the way the admin's step-up works.
 */
export default function EmailCodeDialog({ ownerType }: { ownerType: OwnerType }) {
  const path = ownerType === "reseller" ? "/api/reseller-portal/email-code" : "/api/affiliate/email-code";
  const [open, setOpen] = useState(false);
  const [sentTo, setSentTo] = useState<string | null>(null);
  const [code, setCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const answer = useRef<((ok: boolean) => void) | null>(null);
  const asking = useRef<Promise<boolean> | null>(null);

  const send = useCallback(async () => {
    setBusy(true);
    setError(null);
    try {
      setSentTo((await apiFetch<{ sent_to: string }>(path, { method: "POST", token: signInToken() })).sent_to);
    } catch (err) {
      setError(messageOf(err));
    } finally {
      setBusy(false);
    }
  }, [path]);

  const finish = useCallback((ok: boolean) => {
    setOpen(false);
    answer.current?.(ok);
    answer.current = null;
    asking.current = null;
  }, []);

  useEffect(() => {
    onEmailCodeRequired(() => {
      // Two refused calls share one question.
      asking.current ??= new Promise<boolean>((resolve) => {
        answer.current = resolve;
        setCode("");
        setSentTo(null);
        setOpen(true);
        void send();
      });
      return asking.current;
    });
    return () => onEmailCodeRequired(null);
  }, [send]);

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await apiFetch(`${path}/verify`, { method: "POST", token: signInToken(), body: { code } });
      finish(true);
    } catch (err) {
      setError(messageOf(err));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog open={open} modal onOpenChange={(event: { value?: boolean }) => !event.value && finish(false)}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup>
            <form onSubmit={submit}>
              <DialogHeader>
                <DialogTitle>Enter your email code</DialogTitle>
              </DialogHeader>
              <DialogContent>
                <p className="mb-3 text-sm text-ink-muted">
                  {sentTo ? `We sent a 6-digit code to ${sentTo}. It works for 10 minutes.` : error ? "We could not send a code." : "Sending a code to your email…"}
                </p>
                <label htmlFor="email_code" className="text-[13px] font-semibold text-ink">
                  Code
                </label>
                <Input
                  id="email_code"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  autoFocus
                  maxLength={6}
                  value={code}
                  onChange={(event) => setCode(event.target.value.replace(/\D/g, ""))}
                  className="mt-1.5 w-full font-mono"
                />
                {error && (
                  <p role="alert" className="mt-2 text-sm text-danger-ink">
                    {error}
                  </p>
                )}
                <button type="button" onClick={() => void send()} disabled={busy} className="mt-3 text-[13px] font-semibold text-cyan-ink hover:underline disabled:opacity-50">
                  Send a new code
                </button>
              </DialogContent>
              <DialogFooter>
                <Button type="button" variant="outlined" onClick={() => finish(false)}>
                  Cancel
                </Button>
                <Button type="submit" disabled={busy || code.length !== 6}>
                  Continue
                </Button>
              </DialogFooter>
            </form>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
