"use client";

import { useEffect, useState } from "react";
import { getSignupStatus, type ClipRules } from "@/lib/clip/api";

let cached: Promise<ClipRules | null> | null = null;

/** ADR-148 F8: the rules from `/api/clipper/status`, fetched once per page load and shared. */
export function useClipRules(): ClipRules | null {
  const [rules, setRules] = useState<ClipRules | null>(null);
  useEffect(() => {
    // A failed fetch is not cached, so the next page tries again.
    cached ??= getSignupStatus().then(
      (s) => s.rules,
      () => {
        cached = null;
        return null;
      },
    );
    let live = true;
    cached.then((r) => live && setRules(r));
    return () => {
      live = false;
    };
  }, []);
  return rules;
}
