"use client";

import { useClip } from "@/components/clip/ClipLocale";
import { Notice } from "@/components/clip/kit";

/** ADR-148 2026-12-31 addendum E2: the API gave no answer. The response is an error, so a search engine tries again. */
export default function ClipPublicError() {
  const { t } = useClip();
  return (
    <div className="mx-auto w-full max-w-6xl px-4 py-10 sm:px-6 sm:py-14">
      <Notice tone="danger">{t.common.networkError}</Notice>
    </div>
  );
}
