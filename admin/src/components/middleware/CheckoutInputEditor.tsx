"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { SimpleSelect } from "@/components/ui/select";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { CUSTOMER_NO_SEPARATOR_OPTIONS, EXTRA_FIELD_OPTIONS, PLAYER_ID_FORMAT_OPTIONS, type GameValidationRules } from "@/lib/games";

/**
 * The admin, not any supplier API, decides what a game's checkout
 * needs (ADR-005 addendum). LinkCategoryModal sets it for a new game
 * only; this editor is the one place an existing game's rule changes
 * (ADR-067 2026-11-07 addendum). Reuses linkSupplierProductCategory
 * directly — game_id doesn't change, only validation_rules.
 *
 * ADR-097 decision 16: ONE "Update" button saves the WHOLE
 * `validation_rules` object (every field this editor knows about),
 * never a partial `{extra_field: X}`-only payload. The backend
 * (`SupplierProductController::linkCategory()`) merges since the
 * 2026-10-05 addendum (decision 30), but this editor still owns every
 * key it shows, so one shared save action sends them all.
 */
export default function CheckoutInputEditor({
  initial,
  supplierSlug,
  onUpdate,
}: {
  initial: GameValidationRules | null | undefined;
  /** ADR-097 decision 20 — customer_no_separator only applies to a Digiflazz-linked game; hidden here to match the server-side restriction, not just decoration. */
  supplierSlug: string | null | undefined;
  onUpdate: (rules: GameValidationRules) => Promise<void>;
}) {
  const [extraField, setExtraField] = useState(initial?.extra_field ?? "");
  const [separator, setSeparator] = useState(initial?.customer_no_separator ?? "");
  const [playerIdFormat, setPlayerIdFormat] = useState<string>(initial?.player_id_format ?? "numeric");
  // ADR-097 decision 8 — comma-separated text, same house pattern
  // EditSupplierModal already uses for a "list"-type api_config field
  // (split/trim/filter on save), not a bespoke chip editor.
  const [zoneOptionsText, setZoneOptionsText] = useState((initial?.zone_options ?? []).join(", "));
  const [saving, setSaving] = useState(false);
  const isDigiflazz = supplierSlug === "digiflazz";
  const isZoneId = extraField === "zone_id";

  function parsedZoneOptions(): string[] {
    return zoneOptionsText
      .split(",")
      .map((s) => s.trim())
      .filter(Boolean);
  }

  async function handleUpdate() {
    setSaving(true);
    try {
      await onUpdate({
        extra_field: extraField === "" ? null : (extraField as "server_id" | "zone_id"),
        // Never send a stale separator for a non-Digiflazz game, even
        // if local state somehow still holds one from a prior game.
        customer_no_separator: isDigiflazz && separator !== "" ? (separator as "concat" | "space" | "pipe") : null,
        // Same discipline: never send a stale list for a non-zone_id game.
        zone_options: isZoneId ? parsedZoneOptions() : null,
        player_id_format: playerIdFormat === "text" ? "text" : "numeric",
      });
    } catch (err) {
      notify.error("Could not update checkout input", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-3">
        <label className="w-40 text-sm text-ink-muted">Checkout field</label>
        <SimpleSelect value={extraField} onChange={setExtraField} options={EXTRA_FIELD_OPTIONS} className="w-56" />
      </div>
      <div className="flex flex-col gap-1.5">
        <div className="flex flex-wrap items-center gap-3">
          <label className="w-40 text-sm text-ink-muted">User ID format</label>
          <SimpleSelect value={playerIdFormat} onChange={setPlayerIdFormat} options={PLAYER_ID_FORMAT_OPTIONS} className="w-56" />
        </div>
        <p className="ml-[10.75rem] text-theme-xs text-ink-muted">
          Checked on every channel (storefront, Reseller API, WhatsApp bot). Text allows letters, digits and # . _ -
          (e.g. a Riot ID, JettMain#1234). Server ID is always digits only.
        </p>
      </div>
      {isDigiflazz && (
        <div className="flex flex-wrap items-center gap-3">
          <label className="w-40 text-sm text-ink-muted">customer_no separator</label>
          <SimpleSelect value={separator} onChange={setSeparator} options={CUSTOMER_NO_SEPARATOR_OPTIONS} className="w-56" />
        </div>
      )}
      {isZoneId && (
        <div className="flex flex-col gap-1.5">
          <div className="flex flex-wrap items-center gap-3">
            <label className="w-40 text-sm text-ink-muted">Zone ID options</label>
            <input
              type="text"
              value={zoneOptionsText}
              onChange={(e) => setZoneOptionsText(e.target.value)}
              placeholder="e.g. SouthEastAsia, MENA, Europe"
              className="w-96 rounded-lg border border-border-control bg-surface px-3 py-2 text-sm text-ink placeholder:text-ink-subtle outline-none focus:border-cyan-ink"
            />
          </div>
          <p className="ml-[10.75rem] text-theme-xs text-ink-muted">
            Comma-separated. Whatever string is entered here is forwarded to the supplier verbatim — customers pick
            from this exact list on checkout. Leave empty to keep today&apos;s free-text input for this game.
          </p>
        </div>
      )}
      <div className="flex flex-wrap items-center gap-3">
        <Button size="small" disabled={saving} onClick={handleUpdate}>
          {saving ? "Saving…" : "Update"}
        </Button>
        <code className="rounded bg-subtle px-1.5 py-0.5 text-theme-xs text-ink-muted">
          {JSON.stringify({
            extra_field: extraField === "" ? null : extraField,
            player_id_format: playerIdFormat,
            ...(isDigiflazz ? { customer_no_separator: separator === "" ? null : separator } : {}),
            ...(isZoneId ? { zone_options: parsedZoneOptions() } : {}),
          })}
        </code>
      </div>
    </div>
  );
}
