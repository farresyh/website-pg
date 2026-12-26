import { CaretDoubleRight } from "@phosphor-icons/react/dist/ssr";
import JokiRankStepper from "@/components/joki/JokiRankStepper";
import { useSiteConfig } from "@/context/SiteConfigContext";
import type { useJokiClimb } from "@/hooks/useJokiClimb";
import type { JokiCatalog } from "@/lib/joki";
import { formatMoney, toMinor } from "@/lib/money";
import { jokiQuoteMessage, withPrefill } from "@/lib/whatsapp";

/** Step 1 of `/joki`: any climb by rank with its price breakdown, or a route package. */
export default function JokiClimbStep({ catalog, climb }: { catalog: JokiCatalog; climb: ReturnType<typeof useJokiClimb> }) {
  const { branding, supportHref } = useSiteConfig();
  const { tiers, routes, settings } = catalog;
  const { mode, setMode, from, setFrom, to, setTo, targetMinStop, isExpress, setIsExpress, sellableRoutes, routeId, setRouteId, quote, quoteError } = climb;
  const quotationRoutes = routes.filter((r) => r.is_quotation);
  const tabClass = (active: boolean) =>
    `min-h-9 rounded-md border-2 px-3 py-1 font-display text-[12px] font-bold uppercase tracking-wide transition-all ${
      active ? "border-primary bg-primary text-on-primary neo-sm" : "border-ink bg-surface-container-lowest text-on-surface hover:bg-surface-container-low"
    }`;

  return (
    <>
      {sellableRoutes.length > 0 && (
        <div className="mb-4 flex flex-wrap gap-2">
          <button type="button" className={tabClass(mode === "calculator")} aria-pressed={mode === "calculator"} onClick={() => setMode("calculator")}>
            Any rank
          </button>
          <button type="button" className={tabClass(mode === "route")} aria-pressed={mode === "route"} onClick={() => setMode("route")}>
            Packages <span className="opacity-75">({sellableRoutes.length})</span>
          </button>
        </div>
      )}

      {mode === "calculator" ? (
        <div className="flex flex-col gap-5">
          <div className="rounded-lg border-2 border-ink bg-surface-container-lowest p-3 neo sm:p-4">
            <div className="grid grid-cols-[1fr_auto_1fr] items-start gap-1 sm:gap-6">
              {from && (
                <JokiRankStepper id="joki-from" label="Your rank now" tiers={tiers} value={from} onChange={setFrom} allowGrading maxMythicStars={settings.max_mythic_stars} />
              )}
              <CaretDoubleRight size={22} weight="bold" className="mt-[72px] text-primary-on-surface sm:mt-24" aria-hidden="true" />
              {to && (
                <JokiRankStepper id="joki-to" label="Target rank" tiers={tiers} value={to} onChange={setTo} minStop={targetMinStop} maxMythicStars={settings.max_mythic_stars} />
              )}
            </div>
            <div className="mt-5 border-t-2 border-ink/15 pt-4 text-center" aria-live="polite">
              {quote ? (
                <p className="font-mono text-3xl font-bold text-primary-on-surface" data-testid="joki-climb-price">{formatMoney(toMinor(quote.total_rm), "MYR")}</p>
              ) : quoteError ? null : (
                <p className="font-mono text-3xl font-bold text-on-surface-variant/50">RM—</p>
              )}
              <p className="mt-1 text-xs text-on-surface-variant">Minimum {settings.min_stars} stars per order</p>
            </div>
          </div>

          <label className="flex items-start gap-3 rounded-md border-2 border-ink bg-surface-container-lowest p-3">
            <input type="checkbox" checked={isExpress} onChange={(e) => setIsExpress(e.target.checked)} className="mt-0.5 h-4 w-4 shrink-0" />
            <span>
              <span className="font-display text-[13px] font-bold uppercase">Express</span>
              <span className="block text-xs text-on-surface-variant">{settings.express_description || "Played first, at the Express rate."}</span>
            </span>
          </label>

          {quoteError && <p className="rounded-md border-2 border-danger bg-danger/10 px-3 py-2 text-sm text-danger">{quoteError}</p>}
          {quote && (
            <div className="rounded-md border-2 border-ink bg-surface-container p-3">
              <ul className="flex flex-col gap-1 text-sm">
                {quote.lines.map((line, i) => (
                  <li key={i} className="flex justify-between gap-3">
                    <span className="text-on-surface-variant">
                      {line.label}
                      {line.stars !== null && line.rate_rm !== null && ` · ${line.stars}★ × ${formatMoney(toMinor(line.rate_rm), "MYR", { compact: true })}`}
                    </span>
                    <span className="font-mono font-semibold">{formatMoney(toMinor(line.amount_rm), "MYR")}</span>
                  </li>
                ))}
              </ul>
              <div className="mt-2 flex justify-between border-t-2 border-ink/15 pt-2 font-display text-sm font-bold uppercase">
                <span>Total</span>
                <span className="font-mono text-primary-on-surface">{formatMoney(toMinor(quote.total_rm), "MYR")}</span>
              </div>
              {quote.cheaper_route && (
                <button
                  type="button"
                  onClick={() => {
                    setMode("route");
                    setRouteId(quote.cheaper_route!.package_id);
                  }}
                  className="mt-3 w-full rounded-md border-2 border-ink bg-tertiary px-3 py-2 text-left text-sm font-semibold text-on-tertiary"
                >
                  Cheaper: the {quote.cheaper_route.name} package is {formatMoney(toMinor(quote.cheaper_route.price_rm), "MYR")}. Switch →
                </button>
              )}
            </div>
          )}
          {settings.grading_price_rm > 0 && (
            <p className="text-xs text-on-surface-variant">
              Climbing into Mythic includes Mythic Grading ({formatMoney(toMinor(settings.grading_price_rm), "MYR", { compact: true })}), which guarantees Mythic {settings.grading_lands_at_stars}★.
            </p>
          )}
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
          {sellableRoutes.map((route) => {
            const selected = route.package_id === routeId;
            return (
              <button
                key={route.package_id}
                type="button"
                aria-pressed={selected}
                onClick={() => setRouteId(route.package_id)}
                className={`flex min-h-11 flex-col items-start gap-1 rounded-md border-2 p-3 text-left transition-all ${
                  selected ? "border-primary bg-primary-fixed neo" : "border-ink bg-surface-container-lowest neo-hover hover:bg-surface-container-low"
                }`}
              >
                <span className="font-display text-[13px] font-bold">{route.name}</span>
                <span className="text-xs text-on-surface-variant">{route.from.label} → {route.to.label}</span>
                <span className="font-mono text-[15px] font-bold">{formatMoney(toMinor(route.price_rm ?? 0), "MYR")}</span>
              </button>
            );
          })}
        </div>
      )}

      {quotationRoutes.length > 0 && supportHref && (
        <p className="mt-4 text-xs text-on-surface-variant">
          Need {quotationRoutes.map((r) => r.name).join(", ")}?{" "}
          <a href={withPrefill(supportHref, jokiQuoteMessage(branding.storeName))} target="_blank" rel="noopener noreferrer" className="font-semibold text-primary-on-surface underline">
            Ask us on WhatsApp for a quote
          </a>
          .
        </p>
      )}
    </>
  );
}
