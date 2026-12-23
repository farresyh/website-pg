"use client";

import { useState } from "react";
import { ErrorNote, Panel } from "@/components/composites";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { verifyApplicationEmail } from "@/lib/application";

/**
 * ADR-133 decision 3: the link in the confirmation email; it leads straight on to the details step.
 * Confirming takes a click, not the page load: the token is single-use, and an email security
 * scanner that opens links (or React's development double effect) must not spend it first.
 */
const LINK_GONE = "This link has expired or was already used. You can send the sign-up form again to get a new link.";

export default function VerifyApplicationEmailPage() {
  const [result, setResult] = useState<{ message: string } | null>(null);
  const [busy, setBusy] = useState(false);

  async function confirm() {
    // Read from the query string directly (as `/set-password` does), so no Suspense boundary is needed.
    const token = new URLSearchParams(window.location.search).get("token") ?? "";
    if (token.length !== 64) {
      setResult({ message: LINK_GONE });
      return;
    }
    setBusy(true);
    try {
      window.location.replace((await verifyApplicationEmail(token)).onboarding_url);
      return;
    } catch (err) {
      setResult({ message: err instanceof ApiError && err.status !== 422 ? err.message : LINK_GONE });
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-4">
      {result && <ErrorNote message={result.message} />}
      <Panel title="Confirm your email">
        <div className="space-y-4 p-5">
          <p className="text-sm text-ink-muted">Confirm that this is your email to carry on with your reseller sign-up.</p>
          {result ? (
            <a href="/apply" className="text-sm text-cyan-ink underline underline-offset-2">
              Back to the sign-up form
            </a>
          ) : (
            <Button type="button" onClick={confirm} disabled={busy}>
              {busy ? "Confirming…" : "Confirm my email"}
            </Button>
          )}
        </div>
      </Panel>
    </div>
  );
}
