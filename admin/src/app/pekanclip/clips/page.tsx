"use client";

/** ADR-148 decision 44, W10: every PekanClip clip, or one campaign's (`?campaign_id=`) or one clipper's (`?clipper_id=`). */

import { Suspense } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import ClipsTable from "@/components/pekanclip/ClipsTable";

export default function ClipsPage() {
  return (
    <Suspense fallback={<p className="text-sm text-ink-muted">Loading…</p>}>
      <Clips />
    </Suspense>
  );
}

function Clips() {
  const params = useSearchParams();
  const campaignId = Number(params.get("campaign_id")) || undefined;
  const clipperId = Number(params.get("clipper_id")) || undefined;

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Clips</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Views are the highest count read so far; earnings are net of reversals. A clip counts for 30 days from submission.
          {(campaignId || clipperId) && (
            <>
              {" "}Showing {campaignId ? "one campaign" : "one clipper"} · <Link href="/pekanclip/clips" className="text-brand-600 hover:underline">show all</Link>
            </>
          )}
        </p>
      </div>
      <ClipsTable key={`${campaignId ?? ""}-${clipperId ?? ""}`} campaignId={campaignId} clipperId={clipperId} />
    </div>
  );
}
