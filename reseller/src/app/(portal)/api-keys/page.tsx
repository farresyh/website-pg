"use client";

/**
 * API keys and the delivery webhook. ADR-161: a test key works on the API
 * only, so the portal has no test orders; it hands out the key and its
 * webhook here, beside the live ones. The side is in `?mode=test`, so the
 * docs and the first-order card can link to it.
 */

import { Suspense } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { PageHeader, buttonClass } from "@/components/composites";
import ApiKeysPanel from "@/components/integration/ApiKeysPanel";
import WebhookPanel from "@/components/integration/WebhookPanel";
import { PortalIcon } from "@/components/shell/PortalIcon";
import type { IntegrationMode } from "@/lib/reseller-portal";

const DOCS_URL = "https://docs.pekangame.space";

const MODES: { mode: IntegrationMode; label: string; href: string }[] = [
  { mode: "live", label: "Live", href: "/api-keys" },
  { mode: "test", label: "Test", href: "/api-keys?mode=test" },
];

function Integration() {
  const mode: IntegrationMode = useSearchParams().get("mode") === "test" ? "test" : "live";

  return (
    <>
      <nav aria-label="Key type" className="mb-6 flex gap-1 border-b border-border">
        {MODES.map((item) => (
          <Link
            key={item.mode}
            href={item.href}
            replace
            scroll={false}
            aria-current={mode === item.mode ? "page" : undefined}
            className={`-mb-px border-b-2 px-3.5 py-2.5 text-theme-sm font-medium ${
              mode === item.mode ? "border-cyan-600 text-cyan-ink" : "border-transparent text-ink-muted hover:text-ink"
            }`}
          >
            {item.label}
          </Link>
        ))}
      </nav>

      <p className="mb-4 max-w-3xl text-sm text-ink-muted">
        {mode === "test" ? (
          <>
            For trying your system before you go live. A test key works on the same API, but nothing is charged and nothing reaches a player.
            It only accepts the{" "}
            <a href={`${DOCS_URL}/testing/`} target="_blank" rel="noreferrer" className="font-semibold text-cyan-ink hover:underline">
              test player IDs
            </a>
            . To go live, change to a live key.
          </>
        ) : (
          "Orders placed with a live key are real and are paid from your Purchase Balance."
        )}
      </p>

      {/* Keyed, so a key or secret shown once on one side never stays on screen on the other. */}
      <ApiKeysPanel key={`keys-${mode}`} mode={mode} />
      <WebhookPanel key={`webhook-${mode}`} mode={mode} />
    </>
  );
}

export default function ApiKeysPage() {
  return (
    <div>
      <PageHeader
        title="API Keys"
        subtitle="Connect your own system to the Reseller API."
        action={
          <a href={DOCS_URL} target="_blank" rel="noreferrer" className={buttonClass("secondary")}>
            API documentation <PortalIcon name="external" className="h-3.5 w-3.5" />
          </a>
        }
      />
      <Suspense>
        <Integration />
      </Suspense>
    </div>
  );
}
