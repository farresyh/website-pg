"use client";

import { useCallback, useRef } from "react";

/**
 * Once per page visit (ADR-151 decision 5): `add_to_cart` on the first
 * package, `begin_checkout` on the first "Review & Pay". The guard lives on
 * the component instance, so a new visit (a new mount) starts fresh and a
 * StrictMode double effect or a modal remount does not count twice.
 */
export function useOncePerVisit(): (key: string, fire: () => void) => void {
  const seen = useRef<Set<string>>(new Set());
  return useCallback((key: string, fire: () => void) => {
    if (seen.current.has(key)) return;
    seen.current.add(key);
    fire();
  }, []);
}
