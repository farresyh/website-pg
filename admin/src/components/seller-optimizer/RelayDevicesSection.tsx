"use client";

/**
 * ADR-146 2026-12-10 addendum, Q7 and Q15: the Chromes that relay the
 * optimizer's panel calls. A token is shown once, when the Chrome is added.
 */

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Tag } from "@/components/ui/tag";
import { ApiError } from "@/lib/api-client";
import { type OptimizerState, type RelayDevice, addDevice, getOptimizer, removeDevice } from "@/lib/seller-optimizer";

const STATE: Record<NonNullable<RelayDevice["state"]>, { label: string; severity: "success" | "warn" }> = {
  ready: { label: "Ready", severity: "success" },
  login: { label: "Needs login", severity: "warn" },
  challenge: { label: "Cloudflare check", severity: "warn" },
};

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString("en-MY", { dateStyle: "medium", timeStyle: "short" }) : "never");

export default function RelayDevicesSection({
  state,
  onState,
  onError,
}: {
  state: OptimizerState;
  onState: (s: OptimizerState) => void;
  onError: (message: string) => void;
}) {
  const [name, setName] = useState("");
  const [token, setToken] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function add() {
    setBusy(true);
    try {
      setToken((await addDevice(name.trim())).token);
      setName("");
      onState(await getOptimizer());
    } catch (err) {
      onError(err instanceof ApiError ? err.message : "Could not add the Chrome.");
    } finally {
      setBusy(false);
    }
  }

  async function remove(id: number) {
    setBusy(true);
    try {
      onState(await removeDevice(id));
    } catch (err) {
      onError(err instanceof ApiError ? err.message : "Could not remove the Chrome.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <div className="mb-3">
        <h2 className="text-section-title font-semibold text-ink">Chrome Devices</h2>
        <p className="text-theme-xs text-ink-subtle">
          The Digiflazz panel only answers a real browser, so every run goes through the PekanGame Seller Relay extension in the PekanGame Bot Chrome profile. A run waits up
          to 3 hours for a ready Chrome.
        </p>
      </div>
      <div className="mb-8 rounded-lg border border-border bg-surface p-5">
        <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_auto]">
          <Input aria-label="Computer name" placeholder="Computer name, e.g. Home PC" value={name} onChange={(e) => setName(e.target.value)} />
          <Button disabled={busy || !name.trim()} onClick={add}>
            Add Chrome
          </Button>
        </div>
        {token && (
          <div className="mb-4 rounded-md border border-border bg-warning-surface p-3 text-theme-sm">
            <p className="mb-2 text-warning-ink">Paste this token into the extension&apos;s options now. It is not shown again.</p>
            <Input aria-label="Relay token" readOnly value={token} onFocus={(e: React.FocusEvent<HTMLInputElement>) => e.target.select()} />
          </div>
        )}
        {state.devices.length === 0 ? (
          <p className="text-theme-sm text-ink-subtle">No Chrome added. Runs wait until one is.</p>
        ) : (
          <ul className="divide-y divide-border">
            {state.devices.map((d) => (
              <li key={d.id} className="flex flex-wrap items-center justify-between gap-3 py-2 text-theme-sm">
                <span className="flex flex-wrap items-center gap-2">
                  <span className="font-medium text-ink">{d.name}</span>
                  {d.online && d.state ? <Tag severity={STATE[d.state].severity}>{STATE[d.state].label}</Tag> : <Tag severity="secondary">Offline</Tag>}
                  {d.extension_version && d.extension_version !== state.extension_version && <Tag severity="warn">Extension outdated, reload it</Tag>}
                  <span className="text-ink-muted">· last seen {when(d.last_seen_at)}</span>
                </span>
                <Button size="small" variant="outlined" disabled={busy} onClick={() => remove(d.id)}>
                  Remove
                </Button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </>
  );
}
