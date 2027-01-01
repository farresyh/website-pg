"use client";

/**
 * ADR-146 decision 24: the Digiflazz seller optimizer. Status and settings,
 * the Chromes that relay its panel calls (2026-12-10 addendum), recent runs
 * with a per-SKU drill-down, then per-game policy and SKU pins.
 */

import { useEffect, useState } from "react";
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
import { useListQuery } from "@/hooks/useListQuery";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { OptionSelect } from "@/components/ui/option-select";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import PolicySection from "@/components/seller-optimizer/PolicySection";
import RelayDevicesSection from "@/components/seller-optimizer/RelayDevicesSection";
import {
  type DecisionAction,
  type OptimizerDecision,
  type OptimizerMode,
  type OptimizerRun,
  type OptimizerState,
  OUTCOME_LABELS,
  REASON_LABELS,
  formatIdr,
  formatRm,
  getOptimizer,
  listDecisions,
  listRuns,
  runNow,
  saveOptimizerSettings,
} from "@/lib/seller-optimizer";

const HEAD = "px-5 py-3 text-start text-theme-xs font-medium text-ink-muted";
const CELL = "px-5 py-3 text-theme-sm";

const STATUS: Record<OptimizerRun["status"], { label: string; severity: "success" | "warn" | "danger" | "info" }> = {
  queued: { label: "Waiting for Chrome", severity: "info" },
  completed: { label: "Completed", severity: "success" },
  running: { label: "Running", severity: "info" },
  stopped: { label: "Stopped", severity: "danger" },
  session_expired: { label: "Chrome needs you", severity: "warn" },
};

const TABS: { action: DecisionAction; label: string; count: (r: OptimizerRun) => number }[] = [
  { action: "switch", label: "Switches", count: (r) => r.switches },
  { action: "skip", label: "Reported", count: (r) => r.skips },
  { action: "mismatch", label: "Price mismatches", count: (r) => r.price_mismatches },
];

/** The Select shows nothing for an empty value, so "every SKU" has one; the API takes null. */
const ALL = "all";

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString("en-MY", { dateStyle: "medium", timeStyle: "short" }) : "—");

function errorText(err: unknown, fallback: string) {
  return err instanceof ApiError ? err.message : fallback;
}

export default function SellerOptimizerPage() {
  const [state, setState] = useState<OptimizerState | null>(null);
  const [runs, setRuns] = useState<OptimizerRun[]>([]);
  const [mode, setMode] = useState<OptimizerMode>("off");
  const [riseCap, setRiseCap] = useState("30");
  const [scope, setScope] = useState(ALL);
  const [saving, setSaving] = useState(false);
  const [openRun, setOpenRun] = useState<OptimizerRun | null>(null);
  const [tab, setTab] = useState<DecisionAction>("switch");
  const decisionList = useListQuery(openRun ? `${openRun.id}:${tab}` : null, () => listDecisions(openRun?.id ?? 0, tab));
  // Another run's or tab's rows never show under this one.
  const decisions = decisionList.isCurrent ? decisionList.data : null;
  useEffect(() => {
    if (decisionList.error) notify.error(errorText(decisionList.error, "Could not load the run's decisions."));
  }, [decisionList.error]);

  function applyState(s: OptimizerState) {
    setState(s);
    setMode(s.mode);
    setRiseCap(String(s.rise_cap_pct));
  }

  function load() {
    return Promise.all([getOptimizer(), listRuns()])
      .then(([s, r]) => {
        applyState(s);
        setRuns(r);
      })
      .catch((err: unknown) => notify.error(errorText(err, "Could not load the seller optimizer.")));
  }

  useEffect(() => {
    Promise.all([getOptimizer(), listRuns()])
      .then(([s, r]) => {
        applyState(s);
        setRuns(r);
      })
      .catch((err: unknown) => notify.error(errorText(err, "Could not load the seller optimizer.")));
  }, []);

  const busy = runs.some((r) => r.status === "queued" || r.status === "running");

  // While a run is queued or running, refresh every 15 s so its result appears by itself.
  useEffect(() => {
    if (!busy) return;
    const timer = setInterval(() => {
      Promise.all([getOptimizer(), listRuns()])
        .then(([s, r]) => {
          setState(s);
          setRuns(r);
        })
        .catch(() => {});
    }, 15_000);
    return () => clearInterval(timer);
  }, [busy]);

  async function startRun() {
    try {
      await runNow(scope === ALL ? null : scope);
      notify.success(state?.mode === "live" ? "Live run queued" : "Dry run queued", "It starts once a Chrome is ready and takes about a second per SKU, more when sellers change.");
      await load();
    } catch (err) {
      notify.error(errorText(err, "Could not start a run."));
    }
  }

  function showDecisions(run: OptimizerRun | null, action: DecisionAction) {
    setOpenRun(run);
    setTab(action);
  }

  async function saveSettings() {
    setSaving(true);
    try {
      applyState(await saveOptimizerSettings({ mode, rise_cap_pct: Number(riseCap) }));
      notify.success("Settings saved");
    } catch (err) {
      notify.error(errorText(err, "Could not save the settings."));
    } finally {
      setSaving(false);
    }
  }

  if (!state) return <p className="text-theme-sm text-ink-muted">Loading…</p>;

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-80">
          <h1 className="text-page-title font-semibold text-ink">Seller Optimizer</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Picks each Digiflazz SKU&apos;s seller in the buyer panel: the cheapest available, PG1 and PG2 on two different sellers (ADR-146). Dry run reads the panel and reports
            what it would change. Live also saves the switches of Auto and Trusted-list games, checks the panel afterwards and starts a price sync; Manual games are only reported.
            Every run goes through Chrome on your computer (Chrome Devices below). Run now runs in the current mode (a Dry run when Off), for every SKU switched on in the panel or only the category or game you pick.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <OptionSelect
            ariaLabel="What Run now covers"
            className="w-72 max-w-full"
            value={scope}
            options={[
              { label: "All games", value: ALL },
              ...state.run_scopes.map((s) => ({ label: `${s.value}${s.category ? " (whole category)" : ""} · ${s.skus} SKUs`, value: s.value })),
            ]}
            disabled={busy}
            onChange={setScope}
          />
          <Button variant="outlined" onClick={load}>
            Refresh
          </Button>
          <Button disabled={busy} onClick={startRun}>
            {busy ? "Run in progress" : "Run now"}
          </Button>
        </div>
      </div>

      <div className="mb-8 grid gap-6 rounded-lg border border-border bg-surface p-5 lg:grid-cols-2">
        <div className="space-y-4">
          <div>
            <Label htmlFor="optimizer-mode">Mode</Label>
            <OptionSelect
              id="optimizer-mode"
              className="w-full"
              value={mode}
              options={[
                { label: "Off (no scheduled runs)", value: "off" },
                { label: "Dry run on schedule (read and report only)", value: "dry_run" },
                { label: "Live (save Auto and Trusted-list games)", value: "live" },
              ]}
              onChange={(v) => setMode(v as OptimizerMode)}
            />
            {mode === "live" && (
              <p className="mt-1.5 text-xs text-warning-ink">
                Live changes sellers at Digiflazz for every game on Auto or a Trusted list. Stop the PC script for those games; pin a SKU to keep a hand-picked seller.
              </p>
            )}
          </div>
          <div>
            <Label htmlFor="optimizer-cap">Rise cap %</Label>
            <Input
              id="optimizer-cap"
              type="number"
              value={riseCap}
              onChange={(e) => setRiseCap(e.target.value)}
              hint="When the current seller can't serve, a replacement dearer than this is not taken; the SKU is reported instead."
            />
          </div>
          <Button disabled={saving} onClick={saveSettings}>
            Save Settings
          </Button>
        </div>

        <dl className="grid content-start gap-3 text-theme-sm">
          <div>
            <dt className="text-ink-muted">Schedule</dt>
            <dd className="text-ink">{state.schedule}</dd>
          </div>
          <div>
            <dt className="text-ink-muted">Chrome</dt>
            <dd>
              {state.devices.some((d) => d.online && d.state === "ready") ? <Tag severity="success">Ready</Tag> : <Tag severity="warn">No ready Chrome</Tag>}
            </dd>
          </div>
          <div>
            <dt className="text-ink-muted">Last run</dt>
            <dd className="text-ink">
              {state.last_run ? (
                <>
                  <Tag severity={STATUS[state.last_run.status].severity}>{STATUS[state.last_run.status].label}</Tag> {when(state.last_run.finished_at ?? state.last_run.started_at)}
                  {state.last_run.stop_reason && <p className="mt-1 text-theme-xs text-danger-ink">{state.last_run.stop_reason}</p>}
                </>
              ) : (
                "None yet"
              )}
            </dd>
          </div>
        </dl>
      </div>

      <RelayDevicesSection state={state} onState={applyState} onError={(m) => notify.error(m)} />

      <div className="mb-3">
        <h2 className="text-section-title font-semibold text-ink">Recent Runs</h2>
        <p className="text-theme-xs text-ink-subtle">
          Saving = (current price − chosen price) × units sold in the last 30 days, at the landed cost rate. Saved counts the switches the panel accepted in a Live run; All suggestions counts every switch, saved or not.
        </p>
      </div>
      <div className="mb-8 overflow-hidden rounded-lg border border-border bg-surface">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={runs} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={HEAD}>Started</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Status</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>SKUs read</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Switches</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Reported</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Price mismatches</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Saved / month</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>All suggestions / month</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>{null}</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const r = item as unknown as OptimizerRun;
                    return (
                      <DataTableRow key={r.id}>
                        <DataTableCell className={`${CELL} text-ink`}>
                          {when(r.started_at)}
                          {r.trigger === "admin" && <span className="block text-theme-xs text-ink-subtle">Run now · {r.scope ?? "All games"}</span>}
                        </DataTableCell>
                        <DataTableCell className={CELL}>
                          <Tag severity={STATUS[r.status].severity}>{STATUS[r.status].label}</Tag>
                          <span className="block text-theme-xs text-ink-subtle">{r.mode === "live" ? "Live" : "Dry run"}</span>
                        </DataTableCell>
                        <DataTableCell className={`${CELL} text-ink-muted`}>{r.skus_read}</DataTableCell>
                        <DataTableCell className={`${CELL} text-ink-muted`}>{r.switches}</DataTableCell>
                        <DataTableCell className={`${CELL} text-ink-muted`}>{r.skips}</DataTableCell>
                        <DataTableCell className={`${CELL} text-ink-muted`}>{r.price_mismatches}</DataTableCell>
                        <DataTableCell className={`${CELL} font-medium text-ink`}>{r.mode === "live" ? formatRm(r.saved_monthly_saving_sen) : "—"}</DataTableCell>
                        <DataTableCell className={`${CELL} text-ink-muted`}>{formatRm(r.estimated_monthly_saving_sen)}</DataTableCell>
                        <DataTableCell className={CELL}>
                          <Button size="small" variant="outlined" onClick={() => showDecisions(openRun?.id === r.id ? null : r, "switch")}>
                            {openRun?.id === r.id ? "Hide" : "Details"}
                          </Button>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {runs.length === 0 && <p className="px-5 py-4 text-theme-sm text-ink-subtle">No runs yet. Add a Chrome below and set the mode to Dry run or Live; the next scheduled run fills this in.</p>}
        </div>
      </div>

      {openRun && (
        <div className="mb-8">
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <h2 className="mr-2 text-section-title font-semibold text-ink">Run #{openRun.id}</h2>
            {TABS.map((t) => (
              <Button key={t.action} size="small" variant={tab === t.action ? undefined : "outlined"} onClick={() => showDecisions(openRun, t.action)}>
                {t.label} ({t.count(openRun)})
              </Button>
            ))}
          </div>
          {openRun.stop_reason && <p className="mb-3 text-theme-sm text-danger-ink">{openRun.stop_reason}</p>}
          <div className="overflow-hidden rounded-lg border border-border bg-surface">
            <div className="max-w-full overflow-x-auto">
              <DataTable data={decisions ?? []} dataKey="id" loading={decisionList.loading}>
                <DataTableTableContainer>
                  <DataTableTable>
                    <DataTableTHead className="border-b border-border">
                      <DataTableTHeadRow>
                        <DataTableTHeadCell className={HEAD}>SKU</DataTableTHeadCell>
                        <DataTableTHeadCell className={HEAD}>{tab === "mismatch" ? "Current seller · panel price" : "From"}</DataTableTHeadCell>
                        <DataTableTHeadCell className={HEAD}>{tab === "mismatch" ? "Price list" : "To"}</DataTableTHeadCell>
                        <DataTableTHeadCell className={HEAD}>Reason</DataTableTHeadCell>
                        <DataTableTHeadCell className={HEAD}>Units (30 d)</DataTableTHeadCell>
                        <DataTableTHeadCell className={HEAD}>Est. saving / month</DataTableTHeadCell>
                        {tab === "switch" && <DataTableTHeadCell className={HEAD}>Outcome</DataTableTHeadCell>}
                      </DataTableTHeadRow>
                    </DataTableTHead>
                    <DataTableTBody className="divide-y divide-border">
                      {({ item }) => {
                        const d = item as unknown as OptimizerDecision;
                        return (
                          <DataTableRow key={d.id}>
                            <DataTableCell className={CELL}>
                              <span className="font-medium text-ink">{d.sku}</span>
                              <br />
                              <span className="text-theme-xs text-ink-subtle">{d.game?.name ?? "—"}</span>
                            </DataTableCell>
                            <DataTableCell className={`${CELL} text-ink-muted`}>
                              {d.from_seller ?? "—"}
                              <br />
                              <span className="text-theme-xs">{formatIdr(d.from_price_idr)}</span>
                            </DataTableCell>
                            <DataTableCell className={`${CELL} text-ink-muted`}>
                              {tab === "mismatch" ? (
                                formatIdr(d.pricelist_price_idr)
                              ) : (
                                <>
                                  {d.to_seller ?? "—"}
                                  <br />
                                  <span className="text-theme-xs">{formatIdr(d.to_price_idr)}</span>
                                </>
                              )}
                            </DataTableCell>
                            <DataTableCell className={`${CELL} text-ink`}>{REASON_LABELS[d.reason] ?? d.reason}</DataTableCell>
                            <DataTableCell className={`${CELL} text-ink-muted`}>{d.action === "mismatch" ? "—" : d.units_30d}</DataTableCell>
                            <DataTableCell className={`${CELL} text-ink`}>{formatRm(d.estimated_monthly_saving_sen)}</DataTableCell>
                            {tab === "switch" && (
                              <DataTableCell className={CELL}>
                                <Tag severity={(OUTCOME_LABELS[d.outcome] ?? OUTCOME_LABELS.dry_run).severity}>{(OUTCOME_LABELS[d.outcome] ?? OUTCOME_LABELS.dry_run).label}</Tag>
                              </DataTableCell>
                            )}
                          </DataTableRow>
                        );
                      }}
                    </DataTableTBody>
                  </DataTableTable>
                </DataTableTableContainer>
              </DataTable>
              {decisions?.length === 0 && <p className="px-5 py-4 text-theme-sm text-ink-subtle">Nothing here for this run.</p>}
            </div>
          </div>
        </div>
      )}

      <PolicySection state={state} onState={applyState} onError={(m) => notify.error(m)} />
    </div>
  );
}
