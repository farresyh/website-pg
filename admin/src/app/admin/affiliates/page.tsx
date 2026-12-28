"use client";

/**
 * ADR-058 58b — admin Affiliate Management (RES-1..6) + the
 * affiliate_membership_tiers CRUD (ADR-056 decision 1). super_admin tier,
 * same as Settings / Membership. PrimeReact-Tailwind primitives only
 * (ADR-038) — this screen is new, so nothing to migrate.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import ConfirmModal from "@/components/common/ConfirmModal";
import PageHeader from "@/components/common/PageHeader";
import { useConfirm } from "@/components/common/useConfirm";
import { StatusText } from "@/components/orders/StatusText";
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  listAffiliates,
  getAffiliate,
  createAffiliate,
  updateAffiliate,
  updateAffiliateStatus,
  deleteAffiliate,
  listAffiliateTiers,
  createAffiliateTier,
  updateAffiliateTier,
  deleteAffiliateTier,
  listImpersonationSessions,
  endImpersonationSession,
  type AffiliateRow,
  type AffiliateDetail,
  type AffiliateTier,
  type AffiliateSubscriptionStatus,
} from "@/lib/affiliates";
import ReadinessCell from "@/components/partners/ReadinessCell";
import AffiliateFormModal, { type AffiliateFormSubmitValues } from "@/components/affiliates/AffiliateFormModal";
import AffiliateDetailModal from "@/components/affiliates/AffiliateDetailModal";
import AffiliateTierFormModal from "@/components/affiliates/AffiliateTierFormModal";
import { formatDateTime } from "@/lib/datetime";
import { formatRm } from "@/lib/money";

const SUBSCRIPTION: Record<AffiliateSubscriptionStatus, { severity: string; label: string }> = {
  active: { severity: "success", label: "Active" },
  grace: { severity: "warn", label: "Fee overdue" },
  lapsed: { severity: "danger", label: "Lapsed" },
};

export default function AffiliatesPage() {
  const router = useRouter();
  const session = useClientSession();
  const [busy, setBusy] = useState<number | null>(null);
  const { ask, confirmDialog } = useConfirm();

  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<AffiliateRow | null>(null);
  const [detail, setDetail] = useState<AffiliateDetail | null>(null);
  const [tierFormOpen, setTierFormOpen] = useState(false);
  const [editingTier, setEditingTier] = useState<AffiliateTier | null>(null);
  const [statusTarget, setStatusTarget] = useState<AffiliateRow | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<AffiliateRow | null>(null);
  const [deleteTierTarget, setDeleteTierTarget] = useState<AffiliateTier | null>(null);

  const list = useListQuery(session ? "affiliates" : null, () =>
    Promise.all([listAffiliates(), listAffiliateTiers(), listImpersonationSessions()]),
  );
  const error = listErrorMessage(list.error, "Could not load affiliates.");
  // After an action: the new rows, without dimming the table.
  const refresh = () => list.refresh({ quiet: false });

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
  }, [router]);

  async function guard(key: number, fn: () => Promise<void>, success?: string) {
    if (!session) return;
    setBusy(key);
    try {
      await fn();
      if (success) notify.success(success);
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setBusy(null);
    }
  }

  async function handleCreate(values: AffiliateFormSubmitValues) {
    if (!session) return;
    await createAffiliate(values);
    notify.success("Affiliate created");
    setFormOpen(false);
    await refresh();
  }

  async function handleUpdate(values: AffiliateFormSubmitValues) {
    if (!session || !editing) return;
    await updateAffiliate(editing.id, {
      business_name: values.business_name,
      contact_name: values.contact_name,
      email: values.email,
      phone: values.phone,
      markup_pct: values.markup_pct,
      max_markup_pct: values.max_markup_pct,
      notes: values.notes,
      is_owned: values.is_owned,
      membership_enabled: values.membership_enabled,
      joki_enabled: values.joki_enabled,
      night_market_enabled: values.night_market_enabled,
      regions: values.regions,
    });
    notify.success("Affiliate updated");
    setFormOpen(false);
    setEditing(null);
    await refresh();
  }

  async function openDetail(id: number) {
    if (!session) return;
    await guard(id, async () => {
      setDetail(await getAffiliate(id));
    });
  }

  if (error && !list.data) {
    return <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>;
  }

  if (!session) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  const affiliates = list.data?.[0].affiliates ?? [];
  const tiers = list.data?.[1].tiers ?? [];
  const sessions = list.data?.[2].sessions ?? [];
  const activeSessions = sessions.filter((s) => s.active);

  return (
    <div>
      <PageHeader
        title="Affiliates"
        description="Owners of a branded storefront, and our own brands. The main storefront is always the first row and cannot be deleted."
        updatedAt={list.updatedAt}
        onRefresh={list.reload}
      >
        <Button size="small" onClick={() => { setEditing(null); setFormOpen(true); }}>
          <PlusIcon />
          Add affiliate
        </Button>
      </PageHeader>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>
      )}

      <CardTable
        loading={list.loading}
        empty="No affiliates yet."
        headers={["Business", "Tier", "Earnings", "Orders", "Setup", "Status", "Actions"]}
        rows={affiliates}
        cells={(r) => [
          [
            TD_STRONG,
            <>
              {r.business_name}
              {r.is_primary && <span className="ml-2 text-theme-xs text-ink-subtle">(main)</span>}
              {r.is_owned && !r.is_primary && <span className="ml-2 whitespace-nowrap text-theme-xs text-ink-subtle">(our brand)</span>}
              {r.membership_enabled && <span className="ml-2 text-theme-xs text-cyan-ink">Membership</span>}
              {r.joki_enabled && <span className="ml-2 text-theme-xs text-cyan-ink">Joki</span>}
              {r.night_market_enabled && <span className="ml-2 text-theme-xs text-cyan-ink">Night Market</span>}
              {r.contact_name && <p className="text-theme-xs font-normal text-ink-muted">{r.contact_name}</p>}
            </>,
          ],
          [
            `${TD} whitespace-nowrap`,
            r.subscription ? (
              <>
                {r.subscription.tier_name ?? "—"}
                <span className="block">
                  <StatusText severity={SUBSCRIPTION[r.subscription.status].severity}>{SUBSCRIPTION[r.subscription.status].label}</StatusText>
                </span>
              </>
            ) : (
              <span className="text-ink-subtle">Standard price</span>
            ),
          ],
          [`${TD} whitespace-nowrap`, formatRm(r.earnings_balance_sen)],
          [TD, r.orders_count],
          [TD, <ReadinessCell key="setup" readiness={r.readiness} />],
          ["px-5 py-4", <StatusText key="status" severity={r.status === "active" ? "success" : "secondary"}>{r.status === "active" ? "Active" : "Inactive"}</StatusText>],
          [
            "px-5 py-4",
            <div key="actions" className="flex flex-wrap gap-1.5">
              <Button size="small" variant="outlined" disabled={busy === r.id} onClick={() => openDetail(r.id)}>
                Manage
              </Button>
              <Button size="small" variant="outlined" onClick={() => { setEditing(r); setFormOpen(true); }}>
                Edit
              </Button>
              {!r.is_primary && (
                <>
                  <Button
                    size="small"
                    variant="outlined"
                    disabled={busy === r.id}
                    onClick={() =>
                      r.status === "active"
                        ? setStatusTarget(r)
                        : ask({
                            title: `Activate ${r.business_name}?`,
                            body: "Their storefront opens and takes orders again at once, and their partner portal works in full.",
                            confirmLabel: "Activate",
                            onConfirm: () =>
                              guard(r.id, async () => {
                                await updateAffiliateStatus(r.id, "active");
                                await refresh();
                              }, "Affiliate activated"),
                          })
                    }
                  >
                    {r.status === "active" ? "Deactivate" : "Activate"}
                  </Button>
                  <Button size="small" variant="outlined" severity="danger" onClick={() => setDeleteTarget(r)}>
                    Delete
                  </Button>
                </>
              )}
            </div>,
          ],
        ]}
      />

      {/* Affiliate tiers */}
      <div className="mt-10">
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-section-title font-semibold text-ink">Affiliate tiers</h2>
            <p className="mt-1 max-w-3xl text-theme-xs text-ink-muted">
              The price level of each affiliate, for a monthly fee. Markup % is added to our cost. The fee is taken from
              the affiliate&apos;s earnings.
            </p>
          </div>
          <Button size="small" onClick={() => { setEditingTier(null); setTierFormOpen(true); }}>
            <PlusIcon />
            Add tier
          </Button>
        </div>

        <CardTable
          className=""
          loading={list.loading}
          headers={["Name", "Monthly fee", "Markup %", "Subscribers", "Active", "Actions"]}
          rows={tiers}
          empty="No tiers yet."
          cells={(t) => [
            [TD_STRONG, t.name],
            [`${TD} whitespace-nowrap`, formatRm(t.monthly_fee_sen)],
            [TD, <>{t.markup_percent}%</>],
            [TD, t.subscriptions_count],
            ["px-5 py-4", <StatusText key="active" severity={t.is_active ? "success" : "secondary"}>{t.is_active ? "Yes" : "No"}</StatusText>],
            [
              "px-5 py-4",
              <div key="actions" className="flex gap-1.5">
                <Button size="small" variant="outlined" onClick={() => { setEditingTier(t); setTierFormOpen(true); }}>
                  Edit
                </Button>
                <Button size="small" variant="outlined" severity="danger" onClick={() => setDeleteTierTarget(t)}>
                  Delete
                </Button>
              </div>,
            ],
          ]}
        />
      </div>

      {/* Impersonation log */}
      <div className="mt-10">
        <h2 className="mb-1 text-section-title font-semibold text-ink">Impersonation sessions</h2>
        <p className="mb-4 text-theme-xs text-ink-muted">
          An admin using the partner portal as one of an affiliate&apos;s users. {activeSessions.length} open now. Every session is recorded
          with the admin&apos;s name.
        </p>
        <CardTable
          className=""
          loading={list.loading}
          headers={["Affiliate", "Admin", "Acting as", "Started", "Ended", "Actions"]}
          rows={sessions}
          empty="No impersonation sessions yet."
          cells={(s) => [
            ["px-5 py-4 text-theme-sm text-ink", s.affiliate ?? "—"],
            [TD, s.admin ?? "—"],
            [TD, s.acting_as ?? "—"],
            [`${TD} whitespace-nowrap`, formatDateTime(s.started_at)],
            [TD, s.ended_at ? `${formatDateTime(s.ended_at)} (${s.ended_reason})` : s.active ? <StatusText key="open" severity="warn">Open</StatusText> : "Expired"],
            [
              "px-5 py-4",
              s.active && (
                <Button
                  size="small"
                  variant="outlined"
                  disabled={busy === s.id}
                  onClick={() =>
                    ask({
                      title: "End this impersonation session?",
                      body: `${s.admin ?? "The admin"} is signed out of ${s.affiliate ?? "this affiliate"}'s portal at once. Unsaved work there is lost.`,
                      confirmLabel: "End session",
                      danger: true,
                      onConfirm: () =>
                        guard(s.id, async () => {
                          await endImpersonationSession(s.id);
                          await refresh();
                        }, "Impersonation ended"),
                    })
                  }
                >
                  End
                </Button>
              ),
            ],
          ]}
        />
      </div>

      <AffiliateFormModal
        isOpen={formOpen}
        onClose={() => { setFormOpen(false); setEditing(null); }}
        onSubmit={editing ? handleUpdate : handleCreate}
        editing={editing}
        tiers={tiers}
      />

      {detail && (
        <AffiliateDetailModal
          isOpen={detail !== null}
          onClose={() => setDetail(null)}
          detail={detail}
          tiers={tiers}
          onChanged={(d) => {
            setDetail(d);
            refresh();
          }}
          onRefresh={() => refresh()}
        />
      )}

      <AffiliateTierFormModal
        isOpen={tierFormOpen}
        onClose={() => { setTierFormOpen(false); setEditingTier(null); }}
        editing={editingTier}
        onSubmit={async (values) => {
          if (editingTier) {
            await updateAffiliateTier(editingTier.id, values);
            notify.success("Tier updated");
          } else {
            await createAffiliateTier(values);
            notify.success("Tier created");
          }
          setTierFormOpen(false);
          setEditingTier(null);
          await refresh();
        }}
      />

      {/* Deactivate confirm */}
      <ConfirmModal
        open={statusTarget !== null}
        onClose={() => setStatusTarget(null)}
        title={<>Deactivate {statusTarget?.business_name}?</>}
        confirmLabel="Deactivate"
        danger
        disabled={busy === statusTarget?.id}
        onConfirm={() =>
          statusTarget &&
          guard(statusTarget.id, async () => {
            await updateAffiliateStatus(statusTarget.id, "inactive");
            setStatusTarget(null);
            await refresh();
          }, "Affiliate deactivated")
        }
      >
        <p className="text-sm text-ink-muted">
          Their branded storefront shows &quot;store unavailable&quot; and takes no new orders, their partner portal
          turns read-only, and any live impersonation session ends. Existing earnings stay withdrawable.
        </p>
      </ConfirmModal>

      {/* Delete confirm */}
      <ConfirmModal
        open={deleteTarget !== null}
        onClose={() => setDeleteTarget(null)}
        title={<>Delete {deleteTarget?.business_name}?</>}
        confirmLabel="Delete"
        danger
        disabled={busy === deleteTarget?.id}
        onConfirm={() =>
          deleteTarget &&
          guard(deleteTarget.id, async () => {
            await deleteAffiliate(deleteTarget.id);
            setDeleteTarget(null);
            await refresh();
          }, "Affiliate deleted")
        }
      >
        <p className="text-sm text-ink-muted">
          The storefront and portal close; past orders are kept. Only possible when the earnings balance is exactly
          zero and no withdrawal is waiting.
        </p>
      </ConfirmModal>

      {/* Delete tier confirm */}
      <ConfirmModal
        open={deleteTierTarget !== null}
        onClose={() => setDeleteTierTarget(null)}
        title={<>Delete tier {deleteTierTarget?.name}?</>}
        confirmLabel="Delete"
        danger
        disabled={busy === deleteTierTarget?.id}
        onConfirm={() =>
          deleteTierTarget &&
          guard(deleteTierTarget.id, async () => {
            await deleteAffiliateTier(deleteTierTarget.id);
            setDeleteTierTarget(null);
            await refresh();
          }, "Tier deleted")
        }
      >
        <p className="text-sm text-ink-muted">
          The tier is no longer offered. A tier that an affiliate is still on cannot be deleted; move them first.
        </p>
      </ConfirmModal>

      {confirmDialog}
    </div>
  );
}
