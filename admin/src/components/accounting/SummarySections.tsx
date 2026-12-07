"use client";

/**
 * ADR-083 2026-12-07 addendum, decisions 5 and 11: the Monthly Summary's
 * lines in the backend's sections ("Explained"), or as one flat list to copy
 * into Bukku. Draws only: every sign and section comes from the preview.
 */

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { notify } from "@/components/ui/toast";
import { InfoTooltip } from "@/components/dashboard/InfoTooltip";
import { SegmentedControl } from "@/components/reports/ReportKit";
import type { MonthClose, SummaryLineKey, SummarySection } from "@/lib/accounting-summary";
import { SECTION_TEXT, SUMMARY_LINES, rmAccounting } from "./summaryLines";

const TINT: Record<SummarySection, string> = {
  profit: "bg-success-surface text-success-ink",
  moved: "bg-info-surface text-info-ink",
  envelopes: "bg-subtle text-ink",
  balances: "bg-review-surface text-review-ink",
};

export function SummarySections({ data }: { data: MonthClose }) {
  const [view, setView] = useState<"explained" | "bukku">("explained");
  const [showZeros, setShowZeros] = useState(false);
  const { lines } = data;
  const sections = Object.entries(data.line_sections) as [SummarySection, SummaryLineKey[]][];
  const zeroCount = sections.flatMap(([, keys]) => keys).filter((k) => lines[k] === 0).length;

  async function copyAll() {
    const text = [...sections.flatMap(([, keys]) => keys).map((k) => `${SUMMARY_LINES[k].label}\t${(lines[k] / 100).toFixed(2)}`), `Operating profit\t${(lines.operating_profit_sen / 100).toFixed(2)}`].join("\n");
    try {
      await navigator.clipboard.writeText(text);
      notify.success("Copied", "Every line, label and amount, tab-separated.");
    } catch {
      notify.error("Could not copy", "Your browser blocked the clipboard.");
    }
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <SegmentedControl
          label="Summary view"
          value={view}
          onChange={setView}
          options={[
            { value: "explained", label: "Explained" },
            { value: "bukku", label: "Bukku lines" },
          ]}
        />
        {view === "explained" ? (
          zeroCount > 0 && (
            <button type="button" onClick={() => setShowZeros((v) => !v)} className="text-theme-sm font-medium text-cyan-ink hover:underline">
              {showZeros ? "Hide lines at RM 0.00" : `Show ${zeroCount} line${zeroCount === 1 ? "" : "s"} at RM 0.00`}
            </button>
          )
        ) : (
          <Button size="small" variant="outlined" onClick={() => void copyAll()}>
            Copy all
          </Button>
        )}
      </div>

      {view === "explained" ? (
        sections.map(([section, keys]) => {
          const shown = keys.filter((k) => showZeros || lines[k] !== 0);
          if (shown.length === 0 && section !== "profit") return null;
          return (
            <section key={section} className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
              <header className={`flex flex-wrap items-center justify-between gap-3 px-5 py-3 ${TINT[section]}`}>
                <div>
                  <h2 className="text-section-title font-semibold">{SECTION_TEXT[section].title}</h2>
                  <p className="text-theme-xs text-ink-muted">{SECTION_TEXT[section].sub}</p>
                </div>
                {section === "profit" && <span className="text-section-title font-semibold tabular-nums">{rmAccounting(lines.operating_profit_sen)}</span>}
              </header>
              <ul className="divide-y divide-border">
                {shown.map((key) => (
                  <Line key={key} lineKey={key} data={data} />
                ))}
                {section === "profit" && (
                  <li className="grid grid-cols-[1.75rem_minmax(0,1fr)_auto] items-center gap-2 bg-subtle px-5 py-3">
                    <span className="text-center text-ink-muted" aria-hidden>=</span>
                    <span className="flex items-center gap-1 font-semibold text-ink">
                      Operating profit
                      <InfoTooltip definition="Revenue and the other profit-and-loss lines above, with their signs. It is what the month close shares out into the envelopes. Store credit and envelope spending are deliberately left out." />
                    </span>
                    <span className={`font-semibold tabular-nums ${lines.operating_profit_sen < 0 ? "text-danger-ink" : "text-success-ink"}`}>{rmAccounting(lines.operating_profit_sen)}</span>
                  </li>
                )}
              </ul>
            </section>
          );
        })
      ) : (
        <section className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
          <ul className="divide-y divide-border">
            {sections.flatMap(([, keys]) => keys).map((key) => (
              <li key={key} className="flex items-center justify-between gap-4 px-5 py-2.5 text-theme-sm">
                <span className="inline-flex items-center gap-1 text-ink-muted">
                  {SUMMARY_LINES[key].label}
                  <InfoTooltip definition={SUMMARY_LINES[key].definition} />
                </span>
                <span className="font-mono tabular-nums text-ink">{rmAccounting(lines[key])}</span>
              </li>
            ))}
            <li className="flex items-center justify-between gap-4 border-t-2 border-border-strong px-5 py-3 text-theme-sm font-semibold text-ink">
              <span>Operating profit</span>
              <span className="font-mono tabular-nums">{rmAccounting(lines.operating_profit_sen)}</span>
            </li>
          </ul>
        </section>
      )}
    </div>
  );
}

function Line({ lineKey, data }: { lineKey: SummaryLineKey; data: MonthClose }) {
  const value = data.lines[lineKey];
  const sign = data.profit_terms[lineKey];
  const isDetail = data.detail_of[lineKey] !== undefined;
  // A profit term shows its effect on operating profit: "−" for anything that lowers it.
  const effect = sign === undefined ? value : sign * value;
  const { label, note, definition } = SUMMARY_LINES[lineKey];
  const fallback = lineKey === "cogs_sen" ? data.lines.cogs_fallback_order_count : 0;

  return (
    <li className={`grid grid-cols-[1.75rem_minmax(0,1fr)_auto] items-start gap-2 px-5 py-3 ${isDetail ? "pl-12" : ""}`}>
      <span className="pt-0.5 text-center text-ink-muted" aria-label={sign === undefined ? undefined : effect < 0 ? "minus" : "plus"}>
        {sign === undefined ? "" : effect < 0 ? "−" : "+"}
      </span>
      <div className="min-w-0">
        <p className={`inline-flex items-center gap-1 text-theme-sm ${isDetail ? "text-ink-muted" : "text-ink"}`}>
          {label}
          <InfoTooltip definition={definition} />
        </p>
        <p className="text-theme-xs text-ink-muted">{note}</p>
        {fallback > 0 && (
          <p className="text-theme-xs text-warning-ink">
            {fallback} order{fallback === 1 ? "" : "s"} at their own cost: no deposit drawdown or rate recorded.
          </p>
        )}
      </div>
      <span className={`pt-0.5 tabular-nums text-theme-sm ${isDetail ? "text-ink-muted" : "text-ink"}`}>
        {sign === undefined ? rmAccounting(value) : rmAccounting(Math.abs(effect))}
      </span>
    </li>
  );
}
