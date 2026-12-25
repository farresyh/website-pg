"use client";

/**
 * GAME-1..5/7 — closes the loop from Price Sync Stage 2
 * (/middleware/product-manager): once a Package is promoted there, it
 * exists in the shared `games`/`packages` tables and is immediately
 * `is_active = true` (matches the legacy-confirmed "promote = go
 * live" behavior) — this screen is where admin reviews, edits, and
 * deactivates/deletes it afterward. See docs/prd.md §14's Product
 * Manager workflow note for the full pipeline this closes.
 *
 * Package row layout (STATUS toggle / MARKUP % + Update / computed
 * price, all inline) deliberately mirrors the legacy reference
 * system's own Games screen (legacy-reference-notes.md) rather than a
 * modal-per-field — founder-confirmed as the intended pattern.
 */

import React, { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { useDebouncedValue } from "@/hooks/useDebouncedValue";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type Game,
  type GamePackage,
  type UpdateGameValues,
  type UpdatePackageValues,
  type CreateComboPackageValues,
  type UpdateComboOverrideValues,
  type CreateLoginGameValues,
  type CreateManualPackageValues,
  type CredentialField,
  isLoginGame,
  createLoginGame,
  updateCredentialSchema,
  createManualPackage,
  updatePackageCost,
  listGames,
  listGamePackages,
  updateGame,
  deleteGame,
  updatePackage,
  updatePackageMarkup,
  updatePackageStatus,
  updatePackageDenomination,
  updatePackageCatalogCode,
  deletePackage,
  reorderGames,
  createComboPackage,
  updateComboOverride,
} from "@/lib/games";
import EditGameModal from "@/components/games/EditGameModal";
import EditPackageModal from "@/components/games/EditPackageModal";
import ReorderGamesView from "@/components/games/ReorderGamesView";
import PackagesTable from "@/components/games/PackagesTable";
import DeactivateCascadeDialog from "@/components/games/DeactivateCascadeDialog";
import CreateComboModal from "@/components/games/CreateComboModal";
import ComboOverrideModal from "@/components/games/ComboOverrideModal";
import LoginGameModal from "@/components/games/LoginGameModal";
import { CreateManualPackageModal, ManualCostModal } from "@/components/games/ManualPackageModals";
import { type PlayerValidatorProfile, listPlayerValidatorProfiles } from "@/lib/player-validators";
import { Input } from "@/components/ui/input";
import { SegmentedControl } from "@/components/reports/ReportKit";

export default function GamesPage() {
  const router = useRouter();
  // Read in an effect, not render body — see UserDropdown.tsx for why.
  const session = useClientSession();

  const [search, setSearch] = useState("");
  const debouncedSearch = useDebouncedValue(search);
  const [status, setStatus] = useState<"all" | "active" | "inactive">("all");
  const [error, setError] = useState<string | null>(null);

  const [selected, setSelected] = useState<Game | null>(null);

  const [editingGame, setEditingGame] = useState<Game | null>(null);
  const [editingPackage, setEditingPackage] = useState<GamePackage | null>(null);
  const [validatorProfiles, setValidatorProfiles] = useState<PlayerValidatorProfile[]>([]);

  // ADR-094 Phase 4 — combo composition CRUD + churn-guard confirm state.
  const [creatingCombo, setCreatingCombo] = useState(false);
  const [editingCombo, setEditingCombo] = useState<GamePackage | null>(null);
  const [deactivateCascadeTarget, setDeactivateCascadeTarget] = useState<GamePackage | null>(null);

  // ADR-125 — login games and their manual packages.
  const [loginGameMode, setLoginGameMode] = useState<{ kind: "create" } | { kind: "schema"; game: Game } | null>(null);
  const [addingManualPackage, setAddingManualPackage] = useState(false);
  const [editingCost, setEditingCost] = useState<GamePackage | null>(null);

  // GAME-6 — null = not reordering; an array = reorder mode, loaded
  // unfiltered regardless of the list view's own search/status filter.
  const [reorderGamesList, setReorderGamesList] = useState<Game[] | null>(null);

  // ADR-104 2026-11-26 addendum: both lists load through useListQuery.
  const gameList = useListQuery(session ? JSON.stringify({ debouncedSearch, status }) : null, () =>
    listGames({ search: debouncedSearch || undefined, status: status === "all" ? undefined : status }),
  );
  const games = gameList.data;
  const selectedId = selected?.id ?? null;
  const packageList = useListQuery(selectedId === null ? null : `packages:${selectedId}`, () => listGamePackages(selectedId ?? 0));
  // Another game's packages never show under this one.
  const packages = packageList.isCurrent ? packageList.data : null;
  const listError =
    listErrorMessage(gameList.error, "Could not load games.") ?? listErrorMessage(packageList.error, "Could not load packages.");
  const refreshGames = () => gameList.refresh({ quiet: false });
  const reloadPackages = () => packageList.refresh({ quiet: false });

  function openGame(game: Game) {
    setSelected(game);
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);


  useEffect(() => {
    if (!session) return;

    // Powers the "Player ID Validator" picker in EditGameModal — profiles
    // themselves are created/managed at /middleware/validators, not here.
    listPlayerValidatorProfiles()
      .then(setValidatorProfiles)
      .catch(() => {
        // Non-fatal — the games screen still works, the picker just shows "None" only.
      });
  }, [session]);

  async function handleEditGameSubmit(values: UpdateGameValues) {
    if (!session || !editingGame) return;
    const updated = await updateGame(editingGame.id, values);
    notify.success("Game updated");
    setEditingGame(null);
    await refreshGames();
    if (selected?.id === updated.id) setSelected(updated);
  }

  async function handleDeleteGame() {
    if (!session || !editingGame) return;
    await deleteGame(editingGame.id);
    notify.success("Game deleted");
    setEditingGame(null);
    if (selected?.id === editingGame.id) setSelected(null);
    await refreshGames();
  }

  async function handleEditPackageSubmit(values: UpdatePackageValues) {
    if (!session || !editingPackage || !selected) return;
    await updatePackage(editingPackage.id, values);
    notify.success("Package updated");
    setEditingPackage(null);
    await reloadPackages();
  }

  async function handleDeletePackage() {
    if (!session || !editingPackage || !selected) return;
    await deletePackage(editingPackage.id);
    notify.success("Package deleted");
    setEditingPackage(null);
    await reloadPackages();
    await refreshGames();
  }

  async function startReordering() {
    if (!session) return;
    setError(null);
    try {
      // Always the full unfiltered list — the current search/status
      // filter must never determine what gets a sort_order written.
      setReorderGamesList(await listGames({}));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not load games.");
    }
  }

  async function handleSaveOrder(orderedIds: number[]) {
    if (!session) return;
    await reorderGames(orderedIds);
    notify.success("Game order saved");
    setReorderGamesList(null);
    await refreshGames();
  }

  /**
   * ADR-094 decisions 13/22: the two combo-aware guards are checked
   * client-side first, from data the package list already carries —
   * deactivating with active combo dependents opens the confirm
   * dialog instead of calling the API immediately (decision 13);
   * reactivating a combo with an inactive component is rejected
   * inline, no API call at all (decision 22). The backend re-checks
   * both regardless (defense in depth, not the primary discovery
   * mechanism) — same division of labor as AffiliateFormModal's
   * membership-disable warning.
   */
  async function handleToggleStatus(pkg: GamePackage) {
    if (!session) return;
    setError(null);

    const activating = !pkg.is_active;

    if (!activating && pkg.active_combo_dependents.length > 0) {
      setDeactivateCascadeTarget(pkg);
      return;
    }

    if (activating && pkg.is_combo) {
      const inactive = pkg.components.filter((c) => !c.is_active);
      if (inactive.length > 0) {
        setError(`Cannot reactivate — inactive component(s): ${inactive.map((c) => c.name).join(", ")}`);
        return;
      }
    }

    try {
      await updatePackageStatus(pkg.id, activating);
      notify.success(activating ? "Package activated" : "Package deactivated");
      packageList.mutate((prev) => prev.map((p) => (p.id === pkg.id ? { ...p, is_active: activating } : p)));
    } catch (err) {
      notify.error("Could not update status", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  /** Decision 13's actual cascade, once acknowledged in the confirm dialog. */
  async function handleConfirmDeactivateCascade() {
    if (!session || !deactivateCascadeTarget || !selected) return;
    try {
      await updatePackageStatus(deactivateCascadeTarget.id, false, true);
      notify.success("Package deactivated");
      setDeactivateCascadeTarget(null);
      await reloadPackages();
    } catch (err) {
      notify.error("Could not deactivate", err instanceof ApiError ? err.message : "Action failed.");
      setDeactivateCascadeTarget(null);
    }
  }

  async function handleCreateCombo(values: CreateComboPackageValues) {
    if (!session || !selected) return;
    const { notice } = await createComboPackage(selected.id, values);
    if (notice) notify.warn("Combo created, but not on sale", notice);
    else notify.success("Combo created");
    setCreatingCombo(false);
    await reloadPackages();
    await refreshGames();
  }

  async function handleUpdateComboOverride(values: UpdateComboOverrideValues) {
    if (!session || !editingCombo || !selected) return;
    await updateComboOverride(editingCombo.id, values);
    notify.success("Combo updated");
    setEditingCombo(null);
    await reloadPackages();
  }

  async function handleDeleteCombo() {
    if (!session || !editingCombo || !selected) return;
    await deletePackage(editingCombo.id);
    notify.success("Combo deleted");
    setEditingCombo(null);
    await reloadPackages();
    await refreshGames();
  }

  async function handleUpdateMarkup(pkg: GamePackage, markupPercent: number) {
    if (!session || !selected) return;
    try {
      await updatePackageMarkup(pkg.id, markupPercent);
      notify.success("Markup updated");
      // Refetch, not merge: the combos using this package are repriced
      // server-side too, and only the list endpoint returns them.
      await reloadPackages();
    } catch (err) {
      notify.error("Could not update markup", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleUpdateDenomination(pkg: GamePackage, denomination: number | null) {
    if (!session) return;
    try {
      // Merge, don't replace — same reasoning as handleUpdateMarkup.
      const updated = await updatePackageDenomination(pkg.id, denomination);
      notify.success("Denomination updated");
      packageList.mutate((prev) => prev.map((p) => (p.id === pkg.id ? { ...p, ...updated } : p)));
    } catch (err) {
      notify.error("Could not update denomination", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleUpdateCatalogCode(pkg: GamePackage, catalogCode: string | null) {
    if (!session) return;
    try {
      // Merge, don't replace — same reasoning as handleUpdateMarkup.
      const updated = await updatePackageCatalogCode(pkg.id, catalogCode);
      notify.success("Catalog code updated");
      packageList.mutate((prev) => prev.map((p) => (p.id === pkg.id ? { ...p, ...updated } : p)));
    } catch (err) {
      notify.error("Could not update catalog code", err instanceof ApiError ? err.message : "Action failed.");
    }
  }

  async function handleCreateLoginGame(values: CreateLoginGameValues) {
    const game = await createLoginGame(values);
    notify.success("Login game created");
    setLoginGameMode(null);
    await refreshGames();
    openGame(game);
  }

  async function handleSaveSchema(fields: CredentialField[]) {
    if (!selected) return;
    const updated = await updateCredentialSchema(selected.id, fields);
    notify.success("Login schema saved");
    setLoginGameMode(null);
    setSelected(updated);
  }

  async function handleCreateManualPackage(values: CreateManualPackageValues) {
    if (!selected) return;
    const { notice } = await createManualPackage(selected.id, values);
    if (notice) notify.warn("Manual package created, but not on sale", notice);
    else notify.success("Manual package created");
    setAddingManualPackage(false);
    await reloadPackages();
    await refreshGames();
  }

  async function handleUpdateCost(costSen: number) {
    if (!selected || !editingCost) return;
    await updatePackageCost(editingCost.id, costSen);
    notify.success("Cost updated");
    setEditingCost(null);
    await reloadPackages();
  }

  if (reorderGamesList) {
    return (
      <ReorderGamesView
        initialGames={reorderGamesList}
        onSave={handleSaveOrder}
        onCancel={() => setReorderGamesList(null)}
      />
    );
  }

  if (selected) {
    return (
      <div>
        <button
          onClick={() => setSelected(null)}
          className="mb-4 text-sm text-ink-muted hover:text-ink"
        >
          ← Back to games
        </button>

        <div className="mb-6 flex items-center justify-between">
          <div>
            <h1 className="text-xl font-semibold text-ink">{selected.name}</h1>
            <p className="mt-1 text-sm text-ink-muted">
              {selected.category ?? "Uncategorized"} — {selected.is_active ? "Active" : "Inactive"}
              {isLoginGame(selected) && " — Login game (manual supplier)"}
            </p>
          </div>
          <div className="flex gap-2">
            {isLoginGame(selected) ? (
              <>
                {/* ADR-125: a login game's packages are manual, at a cost agreed with the supplier. */}
                <Button size="small" variant="outlined" onClick={() => setLoginGameMode({ kind: "schema", game: selected })}>Login Form…</Button>
                <Button size="small" variant="outlined" onClick={() => setAddingManualPackage(true)}>Add Package…</Button>
              </>
            ) : (
              /* ADR-094: assembles several of this game's own already-promoted packages into one combo SKU. */
              <Button size="small" variant="outlined" onClick={() => setCreatingCombo(true)}>Create Combo…</Button>
            )}
            <Button size="small" onClick={() => setEditingGame(selected)}>Edit Game</Button>
          </div>
        </div>

        {(error ?? listError) && (
          <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
            {error ?? listError}
          </p>
        )}

        <PackagesTable
          game={selected}
          packages={packages}
          loading={packageList.loading}
          onToggleStatus={handleToggleStatus}
          onUpdateDenomination={handleUpdateDenomination}
          onUpdateCatalogCode={handleUpdateCatalogCode}
          onUpdateMarkup={handleUpdateMarkup}
          onEditCost={setEditingCost}
          onEdit={(pkg) => (pkg.is_combo ? setEditingCombo(pkg) : setEditingPackage(pkg))}
        />

        <EditGameModal
          isOpen={editingGame !== null}
          onClose={() => setEditingGame(null)}
          onSubmit={handleEditGameSubmit}
          onDelete={handleDeleteGame}
          game={editingGame}
          validatorProfiles={validatorProfiles}
          familyOptions={[...new Set((games ?? []).map((g) => g.family).filter((f): f is string => !!f))]}
        />
        <EditPackageModal
          isOpen={editingPackage !== null}
          onClose={() => setEditingPackage(null)}
          onSubmit={handleEditPackageSubmit}
          onDelete={handleDeletePackage}
          pkg={editingPackage}
        />
        <CreateComboModal
          isOpen={creatingCombo}
          onClose={() => setCreatingCombo(false)}
          onSubmit={handleCreateCombo}
          packages={packages ?? []}
        />
        <ComboOverrideModal
          isOpen={editingCombo !== null}
          onClose={() => setEditingCombo(null)}
          onSubmit={handleUpdateComboOverride}
          onDelete={handleDeleteCombo}
          pkg={editingCombo}
        />
        <DeactivateCascadeDialog
          pkg={deactivateCascadeTarget}
          onClose={() => setDeactivateCascadeTarget(null)}
          onConfirm={handleConfirmDeactivateCascade}
        />
        <LoginGameModal mode={loginGameMode} onClose={() => setLoginGameMode(null)} onCreate={handleCreateLoginGame} onSaveSchema={handleSaveSchema} />
        <CreateManualPackageModal open={addingManualPackage} onClose={() => setAddingManualPackage(false)} onSubmit={handleCreateManualPackage} />
        <ManualCostModal pkg={editingCost} onClose={() => setEditingCost(null)} onSubmit={handleUpdateCost} />
      </div>
    );
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Games & Packages</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Review, edit, and manage what&apos;s promoted from Product Manager.
          </p>
        </div>
        <div className="flex gap-2">
          <Button size="small" variant="outlined" onClick={() => setLoginGameMode({ kind: "create" })}>
            New Login Game
          </Button>
          <Button size="small" variant="outlined" onClick={startReordering}>
            Reorder Games
          </Button>
        </div>
      </div>

      {(error ?? listError) && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error ?? listError}
        </p>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="w-full max-w-sm">
          <Input type="search" placeholder="Search games…" aria-label="Search games" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <SegmentedControl
          label="Status"
          value={status}
          onChange={setStatus}
          options={[
            { value: "all", label: "All" },
            { value: "active", label: "Active" },
            { value: "inactive", label: "Inactive" },
          ]}
        />
      </div>

      <LoginGameModal mode={loginGameMode} onClose={() => setLoginGameMode(null)} onCreate={handleCreateLoginGame} onSaveSchema={handleSaveSchema} />

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={games ?? []} dataKey="id" loading={gameList.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Name</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Category</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Packages</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const game = item as unknown as Game;

                    return (
                      <DataTableRow key={game.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                          {game.name} {isLoginGame(game) && <Tag severity="info">Login</Tag>}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{game.category ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{game.packages_count ?? 0}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={game.is_active ? "success" : "secondary"}>
                            {game.is_active ? "Active" : "Inactive"}
                          </Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Button size="small" variant="outlined" onClick={() => session && openGame(game)}>
                            View
                          </Button>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {games?.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No games found.</p>
          )}
        </div>
      </div>
    </div>
  );
}
