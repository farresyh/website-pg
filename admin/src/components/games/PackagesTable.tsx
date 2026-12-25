"use client";

/** One game's packages, edited in the row. Split out of `app/admin/games/page.tsx` (ADR-157), which owns the data and the actions. */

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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { type Game, type GamePackage, isLoginGame } from "@/lib/games";
import { formatRm } from "@/lib/money";

/**
 * Rendered with `key={`${pkg.id}-${pkg.markup_percent}`}` by the
 * caller — remounts fresh (resetting `value` to the latest server
 * state) whenever markup_percent actually changes, same fresh-mount
 * reasoning as the *FormFields components instead of syncing via
 * effect.
 */
function MarkupCell({ pkg, onUpdate }: { pkg: GamePackage; onUpdate: (markupPercent: number) => Promise<void> }) {
  const [value, setValue] = useState(pkg.markup_percent);
  const [saving, setSaving] = useState(false);

  async function handleUpdate() {
    const markupPercent = parseFloat(value);
    if (!Number.isFinite(markupPercent) || markupPercent < 0) return;

    setSaving(true);
    try {
      await onUpdate(markupPercent);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex items-center gap-2">
      <div className="relative">
        <input
          type="text"
          value={value}
          onChange={(e) => setValue(e.target.value)}
          className="h-9 w-20 rounded-lg border border-border-control px-2 pr-5 text-sm bg-surface text-ink focus:outline-2 focus:outline-offset-[-1px] focus:outline-focus-ring"
        />
        <span className="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 text-xs text-ink-subtle">%</span>
      </div>
      <Button size="small" disabled={saving} onClick={handleUpdate}>
        {saving ? "…" : "Update"}
      </Button>
    </div>
  );
}

/**
 * ADR-034 decision 3: the edit-time half of curating denomination —
 * same fresh-mount-per-value-change reasoning as MarkupCell above
 * (`key={`${pkg.id}-${pkg.denomination}`}` at the call site). Empty
 * input submits `null` — an admin can clear a wrongly-set value.
 */
function DenominationCell({ pkg, onUpdate }: { pkg: GamePackage; onUpdate: (denomination: number | null) => Promise<void> }) {
  const [value, setValue] = useState(pkg.denomination === null ? "" : String(pkg.denomination));
  const [saving, setSaving] = useState(false);

  async function handleUpdate() {
    const trimmed = value.trim();
    const denomination = trimmed === "" ? null : parseInt(trimmed, 10);
    if (denomination !== null && (!Number.isFinite(denomination) || denomination < 1)) return;

    setSaving(true);
    try {
      await onUpdate(denomination);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex items-center gap-2">
      <input
        type="text"
        value={value}
        onChange={(e) => setValue(e.target.value)}
        placeholder="—"
        className="h-9 w-16 rounded-lg border border-border-control px-2 text-sm bg-surface text-ink focus:outline-2 focus:outline-offset-[-1px] focus:outline-focus-ring"
      />
      <Button size="small" disabled={saving} onClick={handleUpdate}>
        {saving ? "…" : "Update"}
      </Button>
    </div>
  );
}

/**
 * ADR-075's catalog-code addendum (2026-09-04): the catalog_code
 * counterpart to DenominationCell above, for bundle/pass packages —
 * mutually exclusive with `denomination` (enforced server-side).
 * Uppercased client-side to match the backend's own normalization.
 */
function CatalogCodeCell({ pkg, onUpdate }: { pkg: GamePackage; onUpdate: (catalogCode: string | null) => Promise<void> }) {
  const [value, setValue] = useState(pkg.catalog_code ?? "");
  const [saving, setSaving] = useState(false);

  async function handleUpdate() {
    const trimmed = value.trim().toUpperCase();
    setSaving(true);
    try {
      await onUpdate(trimmed === "" ? null : trimmed);
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex items-center gap-2">
      <input
        type="text"
        value={value}
        onChange={(e) => setValue(e.target.value.toUpperCase())}
        placeholder="—"
        className="h-9 w-16 rounded-lg border border-border-control px-2 text-sm bg-surface text-ink focus:outline-2 focus:outline-offset-[-1px] focus:outline-focus-ring"
      />
      <Button size="small" disabled={saving} onClick={handleUpdate}>
        {saving ? "…" : "Update"}
      </Button>
    </div>
  );
}

interface Props {
  game: Game;
  packages: GamePackage[] | null;
  loading: boolean;
  onToggleStatus: (pkg: GamePackage) => void;
  onUpdateDenomination: (pkg: GamePackage, denomination: number | null) => Promise<void>;
  onUpdateCatalogCode: (pkg: GamePackage, catalogCode: string | null) => Promise<void>;
  onUpdateMarkup: (pkg: GamePackage, markupPercent: number) => Promise<void>;
  onEditCost: (pkg: GamePackage) => void;
  onEdit: (pkg: GamePackage) => void;
}

export default function PackagesTable({
  game,
  packages,
  loading,
  onToggleStatus,
  onUpdateDenomination,
  onUpdateCatalogCode,
  onUpdateMarkup,
  onEditCost,
  onEdit,
}: Props) {
  return (
    <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
      <div className="max-w-full overflow-x-auto">
        <DataTable data={packages ?? []} dataKey="id" loading={loading}>
          <DataTableTableContainer>
            <DataTableTable>
              <DataTableTHead className="border-b border-border">
                <DataTableTHeadRow>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Package</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Denomination</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Catalog Code</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Cost Price</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Markup %</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Affiliate Price</DataTableTHeadCell>
                  <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                </DataTableTHeadRow>
              </DataTableTHead>
              <DataTableTBody className="divide-y divide-border">
                {({ item }) => {
                  const pkg = item as unknown as GamePackage;

                  return (
                    <DataTableRow key={pkg.id}>
                      <DataTableCell className="px-5 py-4 text-theme-sm">
                        <Switch checked={pkg.is_active} onChange={() => onToggleStatus(pkg)} />
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm">
                        <span className="font-medium text-ink">{pkg.name}</span>
                        {pkg.is_combo && <Tag severity="info">Combo</Tag>}
                        {!pkg.is_combo && !pkg.supplier_active && (
                          <Tag severity="warn">Non-Active</Tag>
                        )}
                        <br />
                        {/* ADR-094: a combo has no supplier of its own (decision 3) — show its component count instead. */}
                        <span className="text-theme-xs text-ink-subtle">
                          {pkg.is_combo ? `${pkg.components.length} component(s)` : `Supplier ID: ${pkg.supplier_package_ref}`}
                        </span>
                        {pkg.active_combo_dependents.length > 0 && (
                          <>
                            <br />
                            <span className="text-theme-xs text-warning-ink">
                              Used by {pkg.active_combo_dependents.length} combo(s)
                            </span>
                          </>
                        )}
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm">
                        <DenominationCell
                          key={`${pkg.id}-${pkg.denomination}`}
                          pkg={pkg}
                          onUpdate={(denomination) => onUpdateDenomination(pkg, denomination)}
                        />
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm">
                        <CatalogCodeCell
                          key={`${pkg.id}-${pkg.catalog_code}`}
                          pkg={pkg}
                          onUpdate={(catalogCode) => onUpdateCatalogCode(pkg, catalogCode)}
                        />
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                        {formatRm(pkg.cost_price)}
                        {isLoginGame(game) && !pkg.is_combo && (
                          <>
                            <br />
                            <button type="button" className="text-theme-xs text-cyan-ink hover:underline" onClick={() => onEditCost(pkg)}>
                              Edit cost
                            </button>
                          </>
                        )}
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm">
                        {/* A combo is priced from its components or its override (Edit Combo), never a typed markup. */}
                        {pkg.is_combo ? (
                          <span className="text-ink-muted">{pkg.markup_percent}%</span>
                        ) : (
                          <MarkupCell
                            key={`${pkg.id}-${pkg.markup_percent}`}
                            pkg={pkg}
                            onUpdate={(markupPercent) => onUpdateMarkup(pkg, markupPercent)}
                          />
                        )}
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                        {formatRm(pkg.standard_selling_price)}
                      </DataTableCell>
                      <DataTableCell className="px-5 py-4 text-theme-sm">
                        <Button
                          size="small"
                          variant="outlined"
                          onClick={() => onEdit(pkg)}
                        >
                          Edit
                        </Button>
                      </DataTableCell>
                    </DataTableRow>
                  );
                }}
              </DataTableTBody>
            </DataTableTable>
          </DataTableTableContainer>
        </DataTable>
        {packages?.length === 0 && (
          <p className="p-6 text-center text-sm text-ink-muted">
            {isLoginGame(game)
              ? "No packages yet — use Add Package."
              : "No packages yet — add some via Product Manager (/middleware/product-manager)."}
          </p>
        )}
      </div>
    </div>
  );
}
