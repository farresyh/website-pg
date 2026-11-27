"use client";

import { useSyncExternalStore } from "react";
import type { RecentPurchase } from "@/lib/recent-purchases";
import { timeAgo } from "@/lib/time-ago";

const MIN_ITEMS_PER_COPY = 6;
const SECONDS_PER_ITEM = 4;

// A minute clock for the age labels. The server snapshot is null, so the
// server HTML has no age and the client fills it in after hydration (an age
// rendered on the server would already be off by the time the page is read).
function subscribeMinute(onTick: () => void): () => void {
  const id = setInterval(onTick, 60_000);
  return () => clearInterval(id);
}
const currentMinute = () => Math.floor(Date.now() / 60_000) * 60_000;
const noClockOnServer = () => null;

/**
 * ADR-141 decision 34 (2026-11-27 addendum): a one-line strip under the mobile
 * banner, scrolling this brand's latest real Delivered orders (version B,
 * founder, 2026-11-27: a marquee, so a long package name is never cut). It
 * reuses Testimonials' `.animate-marquee`; holding a finger on it (or a hover)
 * pauses it, and under reduced motion it shows the latest order only, still
 * (`[data-ticker]` in globals.css). Nothing renders when the list is empty.
 */
export default function RecentPurchasesTicker({ items }: { items: RecentPurchase[] }) {
  const now = useSyncExternalStore(subscribeMinute, currentMinute, noClockOnServer);
  if (items.length === 0) return null;

  // The keyframes slide by -50%, so one copy must be wider than the screen:
  // repeat a short list, then render the copy twice (Testimonials' rule).
  const copy = Array.from({ length: Math.ceil(MIN_ITEMS_PER_COPY / items.length) }, () => items).flat();
  const loop = [...copy, ...copy];

  return (
    <div
      data-ticker
      className="mt-4 flex h-10 items-center gap-2.5 overflow-hidden rounded-md border-2 border-ink bg-surface-container-lowest pl-3 text-[13px] neo-sm lg:hidden"
    >
      <span className="flex shrink-0 items-center gap-1.5 rounded-full bg-primary-fixed px-2 py-0.5 font-display text-[10px] font-bold uppercase tracking-wide text-on-primary-fixed">
        <span aria-hidden className="h-1.5 w-1.5 rounded-full bg-success" />
        Recent
      </span>
      <div className="relative min-w-0 flex-1 overflow-hidden">
        {/* Edge fades, as on the testimonial strip, so text slides in and out rather than being cut. */}
        <div aria-hidden className="pointer-events-none absolute inset-y-0 left-0 z-10 w-4 bg-gradient-to-r from-surface-container-lowest to-transparent" />
        <div aria-hidden className="pointer-events-none absolute inset-y-0 right-0 z-10 w-6 bg-gradient-to-l from-surface-container-lowest to-transparent" />
        <ul className="animate-marquee" style={{ animationDuration: `${copy.length * SECONDS_PER_ITEM}s` }} aria-label="Recent purchases">
          {loop.map((item, idx) => {
            const isRepeat = idx >= items.length;
            return (
              <li
                key={idx}
                aria-hidden={isRepeat || undefined}
                data-marquee-repeat={isRepeat || undefined}
                className="flex shrink-0 items-center gap-1.5 whitespace-nowrap pr-6 text-on-surface after:ml-4.5 after:text-outline-variant after:content-['•']"
              >
                <span className="font-bold">{item.game_name}</span>
                <span aria-hidden>·</span>
                <span>{item.package_name}</span>
                {now !== null && (
                  <>
                    <span aria-hidden>·</span>
                    <span className="text-on-surface-variant">{timeAgo(item.delivered_at, now)}</span>
                  </>
                )}
              </li>
            );
          })}
        </ul>
      </div>
    </div>
  );
}
