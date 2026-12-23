/**
 * Founder, 2026-12-23: the self-serve sign-up moves the screen on by itself after a choice, so the
 * applicant never has to scroll to find what comes next. Waits a frame so the element has rendered;
 * respects reduced motion.
 */
export function scrollNext(el: Element | null, block: ScrollLogicalPosition = "start"): void {
  requestAnimationFrame(() => {
    const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    el?.scrollIntoView({ behavior: reduced ? "auto" : "smooth", block });
  });
}

export function scrollTop(): void {
  const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  window.scrollTo({ top: 0, behavior: reduced ? "auto" : "smooth" });
}
