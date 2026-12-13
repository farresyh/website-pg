"use client";

/**
 * ADR-154 2026-12-13 quote addendum, decisions 2, 7 and 13: each foreign
 * region's quote source and buffer, and its selling quote. The HitPay probe
 * stays off until HitPay confirms the daily probe is acceptable. With no
 * valid quote, that region's checkout is closed.
 */

import React, { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Tag } from "@/components/ui/tag";
import { SimpleSelect } from "@/components/ui/select";
import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import { notify } from "@/components/ui/toast";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { type FxQuote, type QuoteSource, type RegionSetting, type RegionsResponse, getRegions, updateRegion } from "@/lib/regions";

const SOURCE_OPTIONS: { value: QuoteSource; label: string }[] = [
  { value: "off", label: "Off (no quote)" },
  { value: "hitpay_probe", label: "HitPay's own rate (probe)" },
  { value: "open_er_api", label: "open.er-api (fallback)" },
];

const SOURCE_LABEL: Record<string, string> = { hitpay_probe: "HitPay probe", open_er_api: "open.er-api" };

function formatDateTime(value: string): string {
  return new Date(value).toLocaleString();
}

/** HitPay's rate against open.er-api's, as a signed percentage. */
function crossCheckGap(quote: FxQuote): string {
  if (quote.cross_check_rate === null) return "skipped";
  const gap = (Number(quote.local_per_myr) / Number(quote.cross_check_rate) - 1) * 100;
  return `${gap >= 0 ? "+" : ""}${gap.toFixed(3)}%`;
}

function RegionCard({ setting, onSaved }: { setting: RegionSetting; onSaved: (data: RegionsResponse) => void }) {
  const [source, setSource] = useState<QuoteSource>(setting.quote_source);
  const [buffer, setBuffer] = useState(String(setting.buffer_bps));
  const [saving, setSaving] = useState(false);
  const bufferValue = Number(buffer);
  const valid = Number.isInteger(bufferValue) && bufferValue >= 0 && bufferValue <= 500;
  const dirty = source !== setting.quote_source || bufferValue !== setting.buffer_bps;
  const quote = setting.quote;

  async function save() {
    setSaving(true);
    try {
      onSaved(await updateRegion(setting.region, { quote_source: source, buffer_bps: bufferValue }));
      notify.success("Saved", "A new buffer applies from the next published quote.");
    } catch (err) {
      notify.error("Could not save", err instanceof ApiError ? err.message : "unknown error");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="rounded-lg border border-border bg-surface p-5">
      <div className="mb-3 flex items-start justify-between">
        <p className="text-section-title font-semibold text-ink">
          {setting.region} · {setting.currency}
        </p>
        <Tag severity={quote ? "success" : "secondary"}>{quote ? "Quote published" : "No quote: checkout closed"}</Tag>
      </div>

      <dl className="mb-4 space-y-1.5 text-theme-sm">
        <div className="flex justify-between gap-2">
          <dt className="text-ink-muted">Today&apos;s selling quote</dt>
          <dd className="text-ink">{quote ? `RM1 = ${quote.local_per_myr} ${quote.currency}` : "—"}</dd>
        </div>
        <div className="flex justify-between gap-2">
          <dt className="text-ink-muted">Source</dt>
          <dd className="text-ink">{quote ? SOURCE_LABEL[quote.source] : "—"}</dd>
        </div>
        <div className="flex justify-between gap-2">
          <dt className="text-ink-muted">Cross-check gap</dt>
          <dd className="text-ink">{quote ? crossCheckGap(quote) : "—"}</dd>
        </div>
        <div className="flex justify-between gap-2">
          <dt className="text-ink-muted">Valid until</dt>
          <dd className="text-ink">{quote ? formatDateTime(quote.valid_until) : "—"}</dd>
        </div>
      </dl>

      <form
        className="space-y-3"
        onSubmit={(e) => {
          e.preventDefault();
          if (valid) void save();
        }}
      >
        <label className="block text-theme-sm text-ink-muted">
          Quote source
          <SimpleSelect value={source} onChange={(v) => setSource(v as QuoteSource)} options={SOURCE_OPTIONS} className="mt-1 w-full" />
        </label>
        <label className="block text-theme-sm text-ink-muted">
          Buffer (basis points, 50 = 0.5%)
          <Input
            type="number"
            min={0}
            max={500}
            value={buffer}
            onChange={(e) => setBuffer(e.target.value)}
            error={!valid}
            hint={valid ? undefined : "0 to 500"}
            className="mt-1 w-full"
          />
        </label>
        <Button type="submit" size="small" variant="outlined" disabled={!valid || !dirty || saving}>
          Save
        </Button>
      </form>
    </div>
  );
}

export default function RegionsPage() {
  const router = useRouter();
  const session = useClientSession();
  const [data, setData] = useState<RegionsResponse | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const refresh = useCallback(() => {
    getRegions()
      .then(setData)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load regions."));
  }, []);

  useEffect(() => {
    if (!session) return;
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [session]);

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-page-title font-semibold text-ink">Regions</h1>
        <p className="mt-1 text-sm text-ink-muted">
          The daily selling quote for each foreign region (ADR-154). HitPay settles at its own daily rate ÷ 1.01; prices
          are computed from the quote × 1.01 plus the buffer. Keep the HitPay probe off until HitPay confirms it.
        </p>
      </div>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {data === null && !error && <p className="text-sm text-ink-muted">Loading…</p>}

      {data !== null && (
        <>
          <div className="mb-6 grid grid-cols-1 gap-4 md:grid-cols-2">
            {data.regions.map((setting) => (
              <RegionCard
                key={`${setting.region}-${setting.quote_source}-${setting.buffer_bps}`}
                setting={setting}
                onSaved={setData}
              />
            ))}
          </div>

          <h2 className="mb-3 text-section-title font-semibold text-ink">Recent quotes</h2>
          <div className="overflow-hidden rounded-lg border border-border bg-surface">
            <div className="max-w-full overflow-x-auto">
              <DataTable data={data.recent_quotes} dataKey="id">
                <DataTableTableContainer>
                  <DataTableTable>
                    <DataTableTHead>
                      <DataTableTHeadRow>
                        {["Published", "Currency", "RM1 =", "Source", "Cross-check gap", "Buffer", "Valid until"].map((h) => (
                          <DataTableTHeadCell key={h} className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">
                            {h}
                          </DataTableTHeadCell>
                        ))}
                      </DataTableTHeadRow>
                    </DataTableTHead>
                    <DataTableTBody>
                      {({ item }) => {
                        const q = item as unknown as FxQuote;

                        return (
                          <DataTableRow key={q.id}>
                            <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatDateTime(q.valid_from)}</DataTableCell>
                            <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{q.currency}</DataTableCell>
                            <DataTableCell className="px-5 py-4 text-theme-sm text-ink">{q.local_per_myr}</DataTableCell>
                            <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{SOURCE_LABEL[q.source]}</DataTableCell>
                            <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{crossCheckGap(q)}</DataTableCell>
                            <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{(q.buffer_bps / 100).toFixed(2)}%</DataTableCell>
                            <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatDateTime(q.valid_until)}</DataTableCell>
                          </DataTableRow>
                        );
                      }}
                    </DataTableTBody>
                  </DataTableTable>
                </DataTableTableContainer>
              </DataTable>
            </div>
          </div>
        </>
      )}
    </div>
  );
}
