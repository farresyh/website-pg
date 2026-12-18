import { cn as _cn } from "@primeuix/utils";
import { extendTailwindMerge } from "tailwind-merge";

/**
 * The `--text-*` font sizes in `app/tokens.css` (ADR-104). tailwind-merge
 * knows only Tailwind's own sizes, so it took `text-theme-sm` for a colour
 * and dropped it when a `text-ink` followed. `utils.test.ts` keeps this list
 * equal to the tokens.
 */
export const FONT_SIZE_TOKENS = ["theme-sm", "theme-xs", "page-title", "metric-lg", "section-title", "overline", "code-id"] as const;

const twMerge = extendTailwindMerge({
  extend: { theme: { text: [...FONT_SIZE_TOKENS] } },
});

/**
 * ADR-038: required by every PrimeReact-Tailwind component to merge
 * class names — see primereact.dev/docs/tailwind/guides/installation/nextjs.
 */
export function cn(...inputs: unknown[]) {
  return twMerge(_cn(...inputs));
}
