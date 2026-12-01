"use client";

import { useSyncExternalStore } from "react";
import { CLIP_SESSION_EVENT, getClipSession, type ClipSession } from "@/lib/clip/session";

// The useSyncExternalStore shape the portal uses for its session (ADR-038 decision 8): the
// snapshot is cached by the raw storage string so React sees a stable value.
let cachedRaw: string | null = null;
let cached: ClipSession | null = null;

function snapshot(): ClipSession | null {
  const raw = window.sessionStorage.getItem("pekanclip_session");
  if (raw !== cachedRaw) {
    cachedRaw = raw;
    cached = getClipSession();
  }
  return cached;
}

function subscribe(callback: () => void): () => void {
  window.addEventListener(CLIP_SESSION_EVENT, callback);
  window.addEventListener("storage", callback);
  return () => {
    window.removeEventListener(CLIP_SESSION_EVENT, callback);
    window.removeEventListener("storage", callback);
  };
}

/** The signed-in clipper on this tab, or null (always null on the server). */
export function useClipSession(): ClipSession | null {
  return useSyncExternalStore(subscribe, snapshot, () => null);
}
