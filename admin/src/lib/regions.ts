import { apiFetch } from "@/lib/api-client";

/** ADR-154 2026-12-13 quote addendum: a foreign region's quote source, buffer and selling quote. */
export type QuoteSource = "off" | "hitpay_probe" | "open_er_api";

export interface FxQuote {
  id: number;
  currency: string;
  /** 1 MYR = this many units of the currency, at mid (decimal string). */
  local_per_myr: string;
  source: Exclude<QuoteSource, "off">;
  /** open.er-api's rate at publish; null when the cross-check was skipped. */
  cross_check_rate: string | null;
  buffer_bps: number;
  valid_from: string;
  valid_until: string;
}

export interface RegionSetting {
  region: string;
  currency: string;
  quote_source: QuoteSource;
  buffer_bps: number;
  quote: FxQuote | null;
}

export interface RegionsResponse {
  regions: RegionSetting[];
  recent_quotes: FxQuote[];
}

export function getRegions() {
  return apiFetch<RegionsResponse>("/api/middleware/regions");
}

export function updateRegion(region: string, body: { quote_source: QuoteSource; buffer_bps: number }) {
  return apiFetch<RegionsResponse>(`/api/middleware/regions/${region}`, { method: "PUT", body });
}
