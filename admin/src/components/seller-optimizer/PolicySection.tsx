"use client";

/**
 * ADR-146 decisions 2 and 15: per-game policy (Auto / Trusted list / Manual)
 * and SKU pins. Trusted sellers are picked from the names the optimizer has
 * already seen for that game's SKUs, plus free text.
 */

import { useState } from "react";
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
import {
  Dialog,
  DialogBackdrop,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogPopup,
  DialogPortal,
  DialogPositioner,
  DialogTitle,
} from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { OptionSelect } from "@/components/ui/option-select";
import { ApiError } from "@/lib/api-client";
import {
  type OptimizerGame,
  type OptimizerState,
  type SellerPolicy,
  addPin,
  listGameSellers,
  removePin,
  saveGamePolicy,
} from "@/lib/seller-optimizer";

const HEAD = "px-5 py-3 text-start text-theme-xs font-medium text-ink-muted";

const POLICY_OPTIONS = [
  { label: "Auto (cheapest available)", value: "auto" },
  { label: "Trusted list", value: "trusted" },
  { label: "Manual (report only, never saved)", value: "manual" },
];

export default function PolicySection({
  state,
  onState,
  onError,
}: {
  state: OptimizerState;
  onState: (s: OptimizerState) => void;
  onError: (message: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [editing, setEditing] = useState<OptimizerGame | null>(null);
  const [known, setKnown] = useState<string[]>([]);
  const [picked, setPicked] = useState<string[]>([]);
  const [extra, setExtra] = useState("");
  const [pinSku, setPinSku] = useState("");
  const [pinNote, setPinNote] = useState("");

  async function run(action: () => Promise<OptimizerState>, fallback: string) {
    if (busy) return false;
    setBusy(true);
    try {
      onState(await action());
      return true;
    } catch (err) {
      onError(err instanceof ApiError ? err.message : fallback);
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function changePolicy(game: OptimizerGame, policy: SellerPolicy) {
    if (policy === "trusted") {
      await openTrusted(game);
      return;
    }
    await run(() => saveGamePolicy(game.id, policy, []), "Could not save the policy.");
  }

  async function openTrusted(game: OptimizerGame) {
    setEditing(game);
    setPicked(game.trusted_sellers);
    setExtra("");
    setKnown([]);
    try {
      setKnown(await listGameSellers(game.id));
    } catch {
      // No snapshot yet: free text still works.
    }
  }

  async function saveTrusted() {
    if (!editing) return;
    const names = Array.from(new Set([...picked, ...extra.split(",").map((s) => s.trim()).filter(Boolean)]));
    if (await run(() => saveGamePolicy(editing.id, "trusted", names), "Could not save the trusted list.")) setEditing(null);
  }

  async function savePin() {
    if (await run(() => addPin(pinSku.trim(), pinNote.trim()), "Could not add the pin.")) {
      setPinSku("");
      setPinNote("");
    }
  }

  const sellers = Array.from(new Set([...known, ...picked])).sort((a, b) => a.localeCompare(b));

  return (
    <>
      <div className="mb-3">
        <h2 className="text-section-title font-semibold text-ink">Per-game Policy</h2>
        <p className="text-theme-xs text-ink-subtle">
          Auto takes the cheapest available seller. Trusted list takes the cheapest among the sellers you trust; an empty list is Manual. Manual is the default: Live never saves it, and each run reports what Auto would do.
        </p>
      </div>
      <div className="mb-8 overflow-hidden rounded-2xl border border-border bg-surface">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={state.games} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={HEAD}>Game</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>SKUs</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Policy</DataTableTHeadCell>
                    <DataTableTHeadCell className={HEAD}>Trusted sellers</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const g = item as unknown as OptimizerGame;
                    return (
                      <DataTableRow key={g.id}>
                        <DataTableCell className="px-5 py-3 text-theme-sm font-medium text-ink">{g.name}</DataTableCell>
                        <DataTableCell className="px-5 py-3 text-theme-sm text-ink-muted">{g.skus}</DataTableCell>
                        <DataTableCell className="px-5 py-3">
                          <OptionSelect
                            ariaLabel={`Policy for ${g.name}`}
                            className="min-w-56"
                            value={g.policy}
                            options={POLICY_OPTIONS}
                            disabled={busy}
                            onChange={(v) => changePolicy(g, v as SellerPolicy)}
                          />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-3 text-theme-sm text-ink-muted">
                          {g.policy === "trusted" ? (
                            <Button size="small" variant="text" onClick={() => openTrusted(g)}>
                              {g.trusted_sellers.length ? g.trusted_sellers.join(", ") : "None (acts as Manual)"}
                            </Button>
                          ) : (
                            "—"
                          )}
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
        </div>
      </div>

      <div className="mb-3">
        <h2 className="text-section-title font-semibold text-ink">SKU Pins</h2>
        <p className="text-theme-xs text-ink-subtle">A pinned SKU keeps the seller you chose by hand. Its pair code never takes that seller.</p>
      </div>
      <div className="mb-8 rounded-2xl border border-border bg-surface p-5">
        <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_2fr_auto]">
          <Input aria-label="SKU code" placeholder="SKU code, e.g. MLBB_MY_WDP_PG1" value={pinSku} onChange={(e) => setPinSku(e.target.value)} />
          <Input aria-label="Why it is pinned" placeholder="Why it is pinned" value={pinNote} onChange={(e) => setPinNote(e.target.value)} />
          <Button disabled={busy || !pinSku.trim() || !pinNote.trim()} onClick={savePin}>
            Pin SKU
          </Button>
        </div>
        {state.pins.length === 0 ? (
          <p className="text-theme-sm text-ink-subtle">No pinned SKUs.</p>
        ) : (
          <ul className="divide-y divide-border">
            {state.pins.map((p) => (
              <li key={p.id} className="flex items-center justify-between gap-3 py-2 text-theme-sm">
                <span>
                  <span className="font-medium text-ink">{p.sku}</span> <span className="text-ink-muted">· {p.note}</span>
                </span>
                <Button size="small" variant="outlined" disabled={busy} onClick={() => run(() => removePin(p.id), "Could not remove the pin.")}>
                  Remove
                </Button>
              </li>
            ))}
          </ul>
        )}
      </div>

      <Dialog open={editing !== null} onOpenChange={(e) => !e.value && setEditing(null)}>
        <DialogPortal>
          <DialogBackdrop />
          <DialogPositioner>
            <DialogPopup className="max-w-lg">
              <DialogHeader>
                <DialogTitle>Trusted sellers · {editing?.name}</DialogTitle>
              </DialogHeader>
              <DialogContent>
                {sellers.length === 0 ? (
                  <p className="mb-3 text-theme-sm text-ink-subtle">No sellers seen for this game yet. They appear after the first Dry run; you can type names below.</p>
                ) : (
                  <div className="mb-3 max-h-72 space-y-1 overflow-y-auto">
                    {sellers.map((name) => (
                      <label key={name} className="flex items-center gap-2 text-theme-sm text-ink">
                        <input
                          type="checkbox"
                          checked={picked.includes(name)}
                          onChange={() => setPicked((prev) => (prev.includes(name) ? prev.filter((n) => n !== name) : [...prev, name]))}
                        />
                        {name}
                      </label>
                    ))}
                  </div>
                )}
                <Input aria-label="More seller names" placeholder="More names, comma-separated (exact, as the panel shows them)" value={extra} onChange={(e) => setExtra(e.target.value)} />
              </DialogContent>
              <DialogFooter>
                <Button variant="outlined" onClick={() => setEditing(null)}>
                  Cancel
                </Button>
                <Button disabled={busy} onClick={saveTrusted}>
                  Save
                </Button>
              </DialogFooter>
            </DialogPopup>
          </DialogPositioner>
        </DialogPortal>
      </Dialog>
    </>
  );
}
