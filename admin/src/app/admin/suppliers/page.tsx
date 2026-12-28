"use client";

/**
 * ADR-125 decision 60: Admin → Partners → Suppliers, super_admin only. Each
 * manual supplier as a partner: its WhatsApp group (where its orders are
 * posted and it replies `.done` / `.gagal`), its reply SLA and its active
 * switch. Switching it off takes its packages off sale (decision 64); on
 * needs a linked group (decision 56). Creating one and its funding mode stay
 * in Middleware → Suppliers; API suppliers never appear here.
 */

import { useState } from "react";
import Link from "next/link";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import ConfirmModal from "@/components/common/ConfirmModal";
import Modal from "@/components/common/Modal";
import PageHeader from "@/components/common/PageHeader";
import { useConfirm } from "@/components/common/useConfirm";
import { StatusText } from "@/components/orders/StatusText";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import WhatsAppGroupLinker from "@/components/whatsapp/WhatsAppGroupLinker";
import {
  listPartnerSuppliers,
  linkSupplierWhatsAppGroup,
  updateSupplierWhatsAppGroupStatus,
  updateSupplierSla,
  updatePartnerSupplierStatus,
  type PartnerSupplier,
} from "@/lib/partner-suppliers";

export default function PartnerSuppliersPage() {
  const session = useClientSession();
  const [busy, setBusy] = useState<number | null>(null);
  const [groupTarget, setGroupTarget] = useState<PartnerSupplier | null>(null);
  const [slaTarget, setSlaTarget] = useState<PartnerSupplier | null>(null);
  const [slaValue, setSlaValue] = useState("");
  const [offTarget, setOffTarget] = useState<PartnerSupplier | null>(null);
  const { ask, confirmDialog } = useConfirm();

  const list = useListQuery(session ? "partner-suppliers" : null, listPartnerSuppliers);
  const suppliers = list.data;
  const listError = listErrorMessage(list.error, "Could not load suppliers.");
  const refresh = list.reload;

  async function guard(id: number, fn: () => Promise<unknown>, success: string) {
    setBusy(id);
    try {
      await fn();
      notify.success(success);
      refresh();
      return true;
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Something went wrong.");
      return false;
    } finally {
      setBusy(null);
    }
  }

  const slaMinutes = Number(slaValue);
  const slaValid = Number.isInteger(slaMinutes) && slaMinutes >= 5 && slaMinutes <= 4320;

  return (
    <div>
      <PageHeader
        title="Suppliers"
        description={
          <>
            Suppliers who top up login orders by hand. Each one gets its orders in its own WhatsApp group and replies there.
            Add a new one in <Link href="/middleware/suppliers" className="underline">Middleware → Suppliers</Link>.
          </>
        }
        updatedAt={list.updatedAt}
        onRefresh={refresh}
      />

      {listError && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{listError}</p>}
      {(suppliers !== null || !listError) && (
        <CardTable
          headers={["Supplier", "WhatsApp group", "Reply time", "Waiting orders", "Status", "Actions"]}
          rows={suppliers ?? []}
          loading={list.loading}
          empty="No manual suppliers yet. Add one in Middleware → Suppliers."
          cells={(s) => {
            const group = s.whatsapp_groups.find((g) => g.is_active) ?? null;
            return [
              [
                TD_STRONG,
                <>
                  {s.name}
                  <p className="text-theme-xs font-normal text-ink-muted">{s.funding_mode === "pay_after" ? "Pay after delivery" : "Prepaid"}</p>
                </>,
              ],
              [
                TD,
                group ? <span className="font-mono text-theme-xs">{group.whatsapp_group_id}</span> : <StatusText severity="warn">No group</StatusText>,
              ],
              [`${TD} whitespace-nowrap`, `${s.reply_sla_minutes} min`],
              [TD, s.pending_orders ? <Link href="/admin/manual-queue" className="underline">{s.pending_orders}</Link> : 0],
              ["px-5 py-4", <StatusText key="status" severity={s.is_active ? "success" : "secondary"}>{s.is_active ? "Active" : "Inactive"}</StatusText>],
              [
                "px-5 py-4",
                <div key="actions" className="flex flex-wrap gap-1.5">
                  <Button size="small" variant="outlined" onClick={() => setGroupTarget(s)}>
                    WhatsApp group
                  </Button>
                  <Button
                    size="small"
                    variant="outlined"
                    onClick={() => {
                      setSlaTarget(s);
                      setSlaValue(String(s.reply_sla_minutes));
                    }}
                  >
                    Reply time
                  </Button>
                  <Button
                    size="small"
                    variant="outlined"
                    disabled={busy === s.id || (!s.is_active && !group)}
                    onClick={() =>
                      s.is_active
                        ? setOffTarget(s)
                        : ask({
                            title: `Activate ${s.name}?`,
                            body: "The packages that were switched off with this supplier go back on sale at once.",
                            confirmLabel: "Activate",
                            onConfirm: () => guard(s.id, () => updatePartnerSupplierStatus(s.id, true), "Supplier activated"),
                          })
                    }
                  >
                    {s.is_active ? "Deactivate" : "Activate"}
                  </Button>
                  {!s.is_active && !group && <p className="w-full text-theme-xs text-ink-subtle">Link a WhatsApp group to activate.</p>}
                </div>,
              ],
            ];
          }}
        />
      )}

      {/* WhatsApp group: link from the shared pending list, unlink, relink */}
      <Modal open={groupTarget !== null} onClose={() => setGroupTarget(null)} title={<>WhatsApp group: {groupTarget?.name}</>} size="2xl">
        <p className="mb-4 text-theme-xs text-ink-muted">
          One active group per supplier. New orders, the login link and reminders are posted there. To
          unlink the group of an active supplier, deactivate the supplier first.
        </p>
        {groupTarget && (
          <WhatsAppGroupLinker
            key={groupTarget.id}
            ownerNoun="supplier"
            loadGroups={() => listPartnerSuppliers().then((list) => list.find((x) => x.id === groupTarget.id)?.whatsapp_groups ?? [])}
            link={(groupId) => linkSupplierWhatsAppGroup(groupTarget.id, groupId)}
            setActive={(groupId, isActive) => updateSupplierWhatsAppGroupStatus(groupTarget.id, groupId, isActive)}
            onChanged={refresh}
          />
        )}
      </Modal>

      {/* Reply SLA */}
      <ConfirmModal
        open={slaTarget !== null}
        onClose={() => setSlaTarget(null)}
        title={<>Reply time: {slaTarget?.name}</>}
        confirmLabel="Save"
        disabled={busy === slaTarget?.id || !slaValid}
        onConfirm={async () => {
          if (!slaTarget) return;
          if (await guard(slaTarget.id, () => updateSupplierSla(slaTarget.id, slaMinutes), "Reply time saved")) setSlaTarget(null);
        }}
      >
        <Label htmlFor="reply_sla_minutes">Minutes to wait before a reminder</Label>
        <Input
          id="reply_sla_minutes"
          type="number"
          min={5}
          max={4320}
          value={slaValue}
          onChange={(e) => setSlaValue(e.target.value)}
          error={slaValue !== "" && !slaValid}
          hint="From 5 to 4320 (3 days), whole minutes. The reminder goes out at the next check, every 15 minutes."
        />
      </ConfirmModal>

      {/* Deactivate confirm */}
      <ConfirmModal
        open={offTarget !== null}
        onClose={() => setOffTarget(null)}
        title={<>Deactivate {offTarget?.name}?</>}
        confirmLabel="Deactivate"
        danger
        disabled={busy === offTarget?.id}
        onConfirm={async () => {
          if (!offTarget) return;
          if (await guard(offTarget.id, () => updatePartnerSupplierStatus(offTarget.id, false), "Supplier deactivated")) setOffTarget(null);
        }}
      >
        <p className="text-sm text-ink-muted">
          Its packages go off sale at once. Orders already waiting stay with this supplier, and it can still
          close them in its group. Activating it again puts back exactly the packages this switched off.
        </p>
      </ConfirmModal>

      {confirmDialog}
    </div>
  );
}
