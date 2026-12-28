"use client";

import { useEffect, useState } from "react";
import Modal from "@/components/common/Modal";
import ScenarioSelect from "@/components/sandbox/ScenarioSelect";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SimpleSelect } from "@/components/ui/select";
import { ApiError } from "@/lib/api-client";
import { listGames, listGamePackages, type Game, type GamePackage } from "@/lib/games";
import { formatRm } from "@/lib/money";
import {
  createSandboxOrder,
  listSandboxBalances,
  scenariosFor,
  type SandboxBalance,
  type SandboxOrderDetail,
  type SandboxScenario,
} from "@/lib/sandboxOrders";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  onCreated: (order: SandboxOrderDetail) => void;
}

/** Unmounts while closed, so each opening starts fresh. */
function Fields({ onClose, onCreated }: Omit<Props, "isOpen">) {
  const [games, setGames] = useState<Game[]>([]);
  const [packages, setPackages] = useState<{ gameId: string; rows: GamePackage[] } | null>(null);
  const [resellers, setResellers] = useState<SandboxBalance[]>([]);

  const [gameId, setGameId] = useState("");
  const [packageId, setPackageId] = useState("");
  const [resellerId, setResellerId] = useState("");
  const [picked, setPicked] = useState<SandboxScenario>("delivered");
  const [playerId, setPlayerId] = useState("");
  const [serverId, setServerId] = useState("");

  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    Promise.all([listGames({ status: "active" }), listSandboxBalances()])
      .then(([gameRows, resellerRows]) => {
        setGames(gameRows);
        setResellers(resellerRows);
      })
      .catch(() => setError("Could not load the games and resellers. Close this and try again."));
  }, []);

  useEffect(() => {
    if (!gameId) return;
    let current = true;
    listGamePackages(Number(gameId))
      .then((rows) => current && setPackages({ gameId, rows: rows.filter((p) => p.is_active) }))
      .catch(() => current && setError("Could not load the packages of this game."));
    return () => {
      current = false;
    };
  }, [gameId]);

  const choices = packages?.gameId === gameId ? packages.rows : null;
  const chosen = choices?.find((p) => String(p.id) === packageId);
  const scenarios = scenariosFor({ isCombo: chosen?.is_combo ?? false, isReseller: resellerId !== "" });
  // A scenario that no longer fits (another package, another payer) falls back to the first one.
  const scenario = scenarios.some((s) => s.value === picked) ? picked : scenarios[0].value;

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      onCreated(
        await createSandboxOrder({
          package_id: Number(packageId),
          scenario,
          reseller_id: resellerId ? Number(resellerId) : undefined,
          player_id: playerId.trim() || undefined,
          server_id: serverId.trim() || undefined,
        }),
      );
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not create the test order.");
      setSubmitting(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      {error && <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>}

      <div>
        <Label htmlFor="sandbox_payer">Paid by</Label>
        <SimpleSelect
          id="sandbox_payer"
          value={resellerId}
          onChange={setResellerId}
          options={[
            { value: "", label: "A storefront customer" },
            ...resellers
              .filter((r) => r.is_active && r.tier_name !== null)
              .map((r) => ({ value: String(r.id), label: `${r.business_name}, test balance ${formatRm(r.test_balance_sen)}` })),
          ]}
        />
        <p className="mt-1.5 text-theme-xs text-ink-muted">
          {resellerId ? "Charged at the reseller's tier price, from its test balance. The real wallet is never touched." : "Counts as paid already. No payment page opens."}
        </p>
      </div>

      <div>
        <Label htmlFor="sandbox_game">Game</Label>
        <SimpleSelect
          id="sandbox_game"
          value={gameId}
          onChange={(value) => {
            setGameId(value);
            setPackageId("");
          }}
          options={[{ value: "", label: "Choose a game" }, ...games.map((g) => ({ value: String(g.id), label: g.name }))]}
        />
      </div>

      <div>
        <Label htmlFor="sandbox_package">Package</Label>
        <SimpleSelect
          id="sandbox_package"
          value={packageId}
          onChange={setPackageId}
          disabled={choices === null}
          options={[
            { value: "", label: !gameId ? "Choose a game first" : choices === null ? "Loading…" : "Choose a package" },
            ...(choices ?? []).map((p) => ({ value: String(p.id), label: `${p.name}${p.is_combo ? " (combo)" : ""}, ${formatRm(p.standard_selling_price)}` })),
          ]}
        />
      </div>

      <ScenarioSelect id="sandbox_scenario" options={scenarios} value={scenario} onChange={setPicked} />

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <Label htmlFor="sandbox_player_id">Player ID (optional)</Label>
          <Input id="sandbox_player_id" placeholder="sandbox-player" value={playerId} onChange={(e) => setPlayerId(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="sandbox_server_id">Server ID (optional)</Label>
          <Input id="sandbox_server_id" value={serverId} onChange={(e) => setServerId(e.target.value)} />
        </div>
      </div>

      <div className="flex items-center justify-end gap-3 pt-2">
        <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
          Cancel
        </Button>
        <Button type="submit" disabled={submitting || !packageId}>
          {submitting ? "Creating…" : "Create test order"}
        </Button>
      </div>
    </form>
  );
}

export default function CreateSandboxOrderModal({ isOpen, onClose, onCreated }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title="Create a test order" size="lg">
      {isOpen && <Fields onClose={onClose} onCreated={onCreated} />}
    </Modal>
  );
}
