"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError } from "@/lib/api-client";

interface Settled<T> {
  key: string | null;
  data: T | null;
  error: unknown;
  /** When the rows on screen arrived (an "Updated 10:42" label). */
  at: Date | null;
}

/**
 * ADR-104 2026-11-26 addendum: the one way an admin list loads.
 *
 * `key` names the request (stringify its filters; `null` waits, e.g. no
 * session yet). A change of key fetches again. A result is kept only if it
 * belongs to the latest request, so a slow older response never lands on
 * top of a newer one. `loading` is true while the latest request is out;
 * `<DataTable loading>` shows skeleton rows with no data and dims the rows
 * with data. No cache: every key change goes to the server.
 *
 * - `reload()`: fetch again and show it (Refresh, after an action).
 * - `refresh()`: fetch again without the dim, errors ignored (push updates);
 *   `refresh({ quiet: false })` reports errors. Resolves to the new rows, or
 *   null when it failed or a newer request superseded it.
 * - `mutate(fn)`: patch the rows in place after an action.
 * - `isCurrent`: the rows on screen were loaded for this `key` (a reload of
 *   the same list), not a different one. Use it where another list's rows
 *   must never show, e.g. a detail view that switches between records.
 *
 * ponytail: superseded requests are ignored, not aborted (no `signal` on the
 * list fetchers); add AbortController if bandwidth ever matters.
 */
export function useListQuery<T>(key: string | null, load: () => Promise<T>) {
  const [nonce, setNonce] = useState(0);
  const requestKey = key === null ? null : `${nonce}:${key}`;
  const [settled, setSettled] = useState<Settled<T>>({ key: null, data: null, error: null, at: null });
  const latest = useRef(0);
  const loadRef = useRef(load);
  // Read by refresh(), which push listeners may hold from an earlier render.
  const keyRef = useRef(requestKey);
  useEffect(() => {
    loadRef.current = load;
    keyRef.current = requestKey;
  });

  const run = useCallback((tag: string, quiet: boolean): Promise<T | null> => {
    const id = ++latest.current;
    return loadRef.current().then(
      (data) => {
        if (id !== latest.current) return null;
        setSettled({ key: tag, data, error: null, at: new Date() });
        return data;
      },
      (error: unknown) => {
        if (id !== latest.current) return null;
        // Keep the rows already on screen; a quiet refresh keeps its error to itself.
        setSettled((prev) => ({ ...prev, key: tag, error: quiet ? prev.error : error }));
        return null;
      },
    );
  }, []);

  useEffect(() => {
    if (requestKey !== null) run(requestKey, false);
  }, [requestKey, run]);

  return {
    data: settled.data,
    loading: requestKey !== null && settled.key !== requestKey,
    error: settled.error,
    updatedAt: settled.at,
    isCurrent: key !== null && settled.key !== null && settled.key.slice(settled.key.indexOf(":") + 1) === key,
    reload: useCallback(() => setNonce((n) => n + 1), []),
    refresh: useCallback(
      ({ quiet = true }: { quiet?: boolean } = {}) => (keyRef.current === null ? Promise.resolve(null) : run(keyRef.current, quiet)),
      [run],
    ),
    mutate: useCallback((fn: (data: T) => T) => setSettled((prev) => (prev.data === null ? prev : { ...prev, data: fn(prev.data) })), []),
  };
}

/** A list's load error as text: the API's own message, else the page's fallback. */
export function listErrorMessage(error: unknown, fallback: string): string | null {
  if (error === null || error === undefined) return null;
  return error instanceof ApiError ? error.message : fallback;
}
