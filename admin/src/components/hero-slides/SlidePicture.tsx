"use client";

import { useState } from "react";

/** A banner's picture at the storefront's own 2:1 crop, or a plain box that says why there is none. */
export default function SlidePicture({ src, className }: { src: string | null; className: string }) {
  const [failed, setFailed] = useState(false);
  const box = `aspect-2/1 rounded-lg border border-border bg-neutral-surface ${className}`;

  if (!src || failed) {
    return (
      <span className={`flex items-center justify-center px-2 text-center text-theme-xs font-normal text-ink-subtle ${box}`}>
        {failed ? "Picture not found" : "No picture"}
      </span>
    );
  }

  return (
    // eslint-disable-next-line @next/next/no-img-element -- any pasted or gallery URL, not an optimizable static asset
    <img src={src} alt="Banner preview" onError={() => setFailed(true)} className={`block object-cover ${box}`} />
  );
}
