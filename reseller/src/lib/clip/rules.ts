import type { ClipRules } from "@/lib/clip/api";
import type { Locale } from "@/lib/clip/i18n";
import { rmShort } from "@/lib/clip/money";

/**
 * ADR-148 F8, G3: the values every rule sentence is filled with (`fill()`), from the panel's
 * settings. One builder for the landing, its metadata, the share image, `llms.txt` and the
 * structured data, so no surface states a figure the others do not.
 */
export function ruleVars(rules: ClipRules, locale: Locale = "en"): Record<string, string | number> {
  return {
    min: rmShort(rules.rate_min_sen),
    // "—" only while a deploy is half out: the site can go live minutes before the API sends these.
    minViews: rules.default_min_views?.toLocaleString(locale === "id" ? "id-ID" : "en-MY") ?? "—",
    cap: rules.default_max_per_clip_sen === undefined ? "—" : rmShort(rules.default_max_per_clip_sen),
    days: rules.tracking_days,
    first: rules.payout_first_day,
    last: rules.payout_last_day,
    my: rmShort(rules.payout_min_my_sen),
    abroad: rmShort(rules.payout_min_foreign_sen),
  };
}
