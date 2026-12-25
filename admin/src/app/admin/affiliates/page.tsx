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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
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
  type ImpersonationSessionRow,
} from "@/lib/affiliates";
import ReadinessCell from "@/components/partners/ReadinessCell";
import AffiliateFormModal, { type AffiliateFormSubmitValues } from "@/components/affiliates/AffiliateFormModal";
import AffiliateDetailModal from "@/components/affiliates/AffiliateDetailModal";
import AffiliateTierFormModal from "@/components/affiliates/AffiliateTierFormModal";
import { formatRm } from "@/lib/money";

const subSeverity: Record<AffiliateSubscriptionStatus, "success" | "warn" | "danger"> = {
  active: "success",
  grace: "warn",
  lapsed: "danger",
};

export default function AffiliatesPage() {
  const router = useRouter();
  const session = useClientSession();
  const [affiliates, setAffiliates] = useState<AffiliateRow[] | null>(null);
  const [tiers, setTiers] = useState<AffiliateTier[]>([]);
  const [sessions, setSessions] = useState<ImpersonationSessionRow[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<AffiliateRow | null>(null);
  const [detail, setDetail] = useState<AffiliateDetail | null>(null);
  const [tierFormOpen, setTierFormOpen] = useState(false);
  const [editingTier, setEditingTier] = useState<AffiliateTier | null>(null);
  const [statusTarget, setStatusTarget] = useState<AffiliateRow | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<AffiliateRow | null>(null);
  const [deleteTierTarget, setDeleteTierTarget] = useState<AffiliateTier | null>(null);

  function refresh() {
    return Promise.all([listAffiliates(), listAffiliateTiers(), listImpersonationSessions()])
      .then(([r, ti, s]) => {
        setAffiliates(r.affiliates);
        setTiers(ti.tiers);
        setSessions(s.sessions);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load affiliates."));
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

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

  if (error && !affiliates) {
    return <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>;
  }

  if (!session || !affiliates) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  const activeSessions = sessions.filter((s) => s.active);

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-ink">Affiliates</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Branded-storefront owners. The primary storefront is the first row and can&apos;t be deleted.
          </p>
        </div>
        <Button onClick={() => { setEditing(null); setFormOpen(true); }}>
          <PlusIcon />
          Add Affiliate
        </Button>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>
      )}

      <CardTable
        className="shadow-xs"
        headers={["Business", "Tier", "Earnings", "Orders", "Setup", "Status", "Actions"]}
        rows={affiliates}
        cells={(r) => [
          [
            TD_STRONG,
            <>
              {r.business_name}
              {r.is_primary && <span className="ml-2 text-theme-xs text-ink-subtle">(primary)</span>}
              {r.is_owned && !r.is_primary && <span className="ml-2 text-theme-xs text-ink-subtle">(our brand)</span>}
              {r.membership_enabled && <span className="ml-2 text-theme-xs text-cyan-ink">membership</span>}
              {r.joki_enabled && <span className="ml-2 text-theme-xs text-cyan-ink">joki</span>}
              {r.night_market_enabled && <span className="ml-2 text-theme-xs text-cyan-ink">night market</span>}
              {r.contact_name && <p className="text-theme-xs font-normal text-ink-muted">{r.contact_name}</p>}
            </>,
          ],
          [
            TD,
            r.subscription ? (
              <span className="flex items-center gap-2">
                {r.subscription.tier_name ?? "—"}
                <Tag severity={subSeverity[r.subscription.status]}>{r.subscription.status}</Tag>
              </span>
            ) : (
              <span className="text-ink-subtle">walk-in rate</span>
            ),
          ],
          [TD, formatRm(r.earnings_balance_sen)],
          [TD, r.orders_count],
          [TD, <ReadinessCell key="setup" readiness={r.readiness} />],
          ["px-5 py-4", <Tag key="status" severity={r.status === "active" ? "success" : "secondary"}>{r.status}</Tag>],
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
                        : guard(r.id, async () => {
                            await updateAffiliateStatus(r.id, "active");
                            await refresh();
                          }, "Affiliate activated")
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
            <h2 className="text-base font-semibold text-ink">Affiliate Tiers</h2>
            <p className="text-theme-xs text-ink-muted">
              Paid monthly subscription tiers (ADR-056). Markup % is applied over supplier cost price. Fee is
              collected from the affiliate&apos;s earnings balance.
            </p>
          </div>
          <Button size="small" onClick={() => { setEditingTier(null); setTierFormOpen(true); }}>
            <PlusIcon />
            Add Tier
          </Button>
        </div>

        <CardTable
          className="shadow-xs"
          headers={["Name", "Monthly fee", "Markup %", "Subscribers", "Active", "Actions"]}
          rows={tiers}
          empty="No tiers yet."
          cells={(t) => [
            [TD_STRONG, t.name],
            [TD, formatRm(t.monthly_fee_sen)],
            [TD, <>{t.markup_percent}%</>],
            [TD, t.subscriptions_count],
            ["px-5 py-4", <Tag key="active" severity={t.is_active ? "success" : "secondary"}>{t.is_active ? "yes" : "no"}</Tag>],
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
        <h2 className="mb-1 text-base font-semibold text-ink">Impersonation sessions</h2>
        <p className="mb-4 text-theme-xs text-ink-muted">
          {activeSessions.length} active. Every session is audited with the acting admin&apos;s identity (RES-4).
        </p>
        <CardTable
          className="shadow-xs"
          headers={["Affiliate", "Admin", "Acting as", "Started", "Ended", "Actions"]}
          rows={sessions}
          empty="No impersonation sessions yet."
          cells={(s) => [
            ["px-5 py-4 text-theme-sm text-ink", s.affiliate ?? "—"],
            [TD, s.admin ?? "—"],
            [TD, s.acting_as ?? "—"],
            [TD, new Date(s.started_at).toLocaleString("en-MY")],
            [TD, s.ended_at ? `${new Date(s.ended_at).toLocaleString("en-MY")} (${s.ended_reason})` : <Tag severity="warn">active</Tag>],
            [
              "px-5 py-4",
              s.active && (
                <Button
                  size="small"
                  variant="outlined"
                  disabled={busy === s.id}
                  onClick={() =>
                    guard(s.id, async () => {
                      await endImpersonationSession(s.id);
                      await refresh();
                    }, "Impersonation ended")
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
          Soft-delete — order history is kept. Only allowed when the earnings balance is exactly zero and no
          withdrawal is pending or approved.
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
          Soft-delete. Blocked if any affiliate has an active or grace subscription on this tier.
        </p>
      </ConfirmModal>
    </div>
  );
}
