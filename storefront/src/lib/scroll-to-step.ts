import type { RefObject } from "react";

/**
 * Brings a step into view without a manual scroll — mobile/tablet only
 * (< lg, the same breakpoint the layout itself switches on): desktop's
 * two-column layout already keeps the steps and the sidebar in view side
 * by side, so a scroll jump there would be an unrequested, more jarring
 * surprise for a mouse-driven visitor. Scrolls by a manually computed
 * offset, not bare `scrollIntoView`, because the sticky `SiteHeader`
 * would otherwise sit on top of and hide the step's own title. Skipped
 * for a visitor who has asked the OS to reduce motion.
 */
export function scrollToStep(ref: RefObject<HTMLDivElement | null>) {
  if (window.matchMedia("(min-width: 1024px)").matches) return;
  const target = ref.current;
  if (!target) return;
  const headerHeight = document.querySelector("header")?.getBoundingClientRect().height ?? 0;
  const top = target.getBoundingClientRect().top + window.scrollY - headerHeight - 12;
  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  window.scrollTo({ top, behavior: reduceMotion ? "auto" : "smooth" });
}
