import type { ClipRules } from "@/lib/clip/api";
import { rmShort } from "@/lib/clip/money";

/**
 * ADR-148 F8, G3: the values every rule sentence is filled with (`fill()`), from the panel's
 * settings. One builder for the landing, its metadata, the share image, `llms.txt` and the
 * structured data, so no surface states a figure the others do not.
 */
export function ruleVars(rules: ClipRules): Record<string, string | number> {
  return {
    min: rmShort(rules.rate_min_sen),
    max: rmShort(rules.rate_max_sen),
    days: rules.tracking_days,
    first: rules.payout_first_day,
    last: rules.payout_last_day,
    my: rmShort(rules.payout_min_my_sen),
    abroad: rmShort(rules.payout_min_foreign_sen),
  };
}
