"use client";

/**
 * ADR-072/073 PR-B — admin Reseller (prepaid-wallet) account management:
 * register account, assign tier, activate/deactivate + the reseller_tiers
 * CRUD (ADR-073 decision 1). super_admin tier, same as Affiliates.
 * PrimeReact-Tailwind primitives only (ADR-038) — this screen is new.
 *
 * PR-D added order-placing logic; PR-E (ADR-074) added the "API Keys"
 * row action (`ResellerApiKeysModal`, issue/revoke); PR-F (ADR-075)
 * added "WhatsApp Groups" (`ResellerWhatsAppGroupsModal`, link/unlink
 * against the platform-wide pending list); PR-G added "Portal Users"
 * (`ResellerPortalUsersModal`, admin-triggered set-password invite —
 * registration itself stays admin-created, no self-serve signup, PR-G
 * planning addendum decision 1). This closes the ADR-072..075 family —
 * see the phasing note in `docs/adr.md`.
 */

import { useEffect, useState } from "react";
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
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogTitle,
  DialogContent,
  DialogFooter,
} from "@/components/ui/dialog";
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { SimpleSelect } from "@/components/ui/select";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  listResellers,
  createInternalReseller,
  updateReseller,
  updateResellerStatus,
  assignResellerTier,
  formatTierDate,
  nextFirstInKL,
  listResellerTiers,
  createResellerTier,
  updateResellerTier,
  deleteResellerTier,
  type ResellerRow,
  type ResellerTier,
} from "@/lib/resellers";
import ResellerFormModal, { type ResellerFormSubmitValues } from "@/components/resellers/ResellerFormModal";
import ResellerTierFormModal from "@/components/resellers/ResellerTierFormModal";
import ResellerWalletModal from "@/components/resellers/ResellerWalletModal";
import ResellerCloseModal from "@/components/resellers/ResellerCloseModal";
import ResellerRebateEligibilityModal from "@/components/resellers/ResellerRebateEligibilityModal";
import ResellerApiKeysModal from "@/components/resellers/ResellerApiKeysModal";
import ReadinessCell from "@/components/partners/ReadinessCell";
import ResellerWebhookModal from "@/components/resellers/ResellerWebhookModal";
import ResellerWhatsAppGroupsModal from "@/components/resellers/ResellerWhatsAppGroupsModal";
import ResellerPortalUsersModal from "@/components/resellers/ResellerPortalUsersModal";
import ResellerStatusCell from "@/components/resellers/ResellerStatusCell";
import Link from "next/link";
import InviteApplicantModal from "@/components/partner-applications/InviteApplicantModal";

function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

const TH = "px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400";
const TD = "px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400";

type StatusFilter = "all" | "active" | "dormant" | "manual";

const STATUS_FILTERS: { value: StatusFilter; label: string }[] = [
  { value: "all", label: "All statuses" },
  { value: "active", label: "Active" },
  { value: "dormant", label: "Deactivated for inactivity" },
  { value: "manual", label: "Deactivated by an admin" },
];

function matchesStatus(r: ResellerRow, f: StatusFilter): boolean {
  return f === "all" || (f === "active" ? r.is_active : !r.is_active && r.deactivation_reason === f);
}

export default function ResellersPage() {
  const router = useRouter();
  const session = useClientSession();
  const [resellers, setResellers] = useState<ResellerRow[] | null>(null);
  const [tiers, setTiers] = useState<ResellerTier[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<ResellerRow | null>(null);
  const [internalForm, setInternalForm] = useState(false);
  const [inviteOpen, setInviteOpen] = useState(false);
  const [tierFormOpen, setTierFormOpen] = useState(false);
  const [editingTier, setEditingTier] = useState<ResellerTier | null>(null);
  const [statusTarget, setStatusTarget] = useState<ResellerRow | null>(null);
  const [closeTarget, setCloseTarget] = useState<ResellerRow | null>(null);
  const [rebateTarget, setRebateTarget] = useState<ResellerRow | null>(null);
  const [deleteTierTarget, setDeleteTierTarget] = useState<ResellerTier | null>(null);
  const [tierTarget, setTierTarget] = useState<ResellerRow | null>(null);
  const [tierSelectValue, setTierSelectValue] = useState<string>("");
  const [walletTarget, setWalletTarget] = useState<ResellerRow | null>(null);
  const [apiKeysTarget, setApiKeysTarget] = useState<ResellerRow | null>(null);
  const [webhookTarget, setWebhookTarget] = useState<ResellerRow | null>(null);
  const [whatsAppGroupsTarget, setWhatsAppGroupsTarget] = useState<ResellerRow | null>(null);
  const [portalUsersTarget, setPortalUsersTarget] = useState<ResellerRow | null>(null);
  // ADR-142 decisions 25–26: is auto-deactivation on, and the status filter.
  const [dormancy, setDormancy] = useState<{ enabled: boolean; days: number } | null>(null);
  const [statusFilter, setStatusFilter] = useState<StatusFilter>("all");

  function refresh() {
    return Promise.all([listResellers(), listResellerTiers()])
      .then(([r, ti]) => {
        setResellers(r.resellers);
        setDormancy(r.dormancy);
        setTiers(ti.tiers);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load resellers."));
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

  async function handleCreate(values: ResellerFormSubmitValues) {
    if (!session || values.reseller_tier_id === null || !values.contact_name || !values.email) return;
    const create = {
      business_name: values.business_name,
      contact_name: values.contact_name,
      email: values.email,
      phone: values.phone,
      reseller_tier_id: values.reseller_tier_id,
      notes: values.notes,
    };
    // ADR-133 2026-11-01: a real reseller comes from an application (Invite directly); this form only makes internal accounts.
    await createInternalReseller({ ...create, reason: values.reason ?? "" });
    notify.success("Internal account created, invite sent");
    setFormOpen(false);
    setInternalForm(false);
    await refresh();
  }

  async function handleUpdate(values: ResellerFormSubmitValues) {
    if (!session || !editing) return;
    await updateReseller(editing.id, {
      business_name: values.business_name,
      contact_name: values.contact_name,
      email: values.email,
      phone: values.phone,
      notes: values.notes,
    });
    notify.success("Reseller updated");
    setFormOpen(false);
    setEditing(null);
    await refresh();
  }

  if (error && !resellers) {
    return <p className="rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>;
  }

  if (!session || !resellers) {
    return <p className="text-sm text-gray-500 dark:text-gray-400">Loading…</p>;
  }

  const shown = resellers.filter((r) => matchesStatus(r, statusFilter));

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-gray-800 dark:text-white/90">Resellers</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Prepaid-wallet wholesale buyers (Reseller API / Bot channels). Distinct from Affiliates — a reseller
            spends from a deposited balance, never earns.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="outlined" onClick={() => { setEditing(null); setInternalForm(true); setFormOpen(true); }}>
            Create internal account
          </Button>
          <Button onClick={() => setInviteOpen(true)}>
            <PlusIcon />
            Invite directly
          </Button>
        </div>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>
      )}

      <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
        <SimpleSelect
          value={statusFilter}
          onChange={(v) => setStatusFilter(v as StatusFilter)}
          options={STATUS_FILTERS}
          className="w-60"
        />
        {dormancy && (
          <Link href="/admin/settings?tab=resellers" className="text-theme-xs text-ink-subtle hover:underline">
            Auto-deactivate: {dormancy.enabled ? `On · ${dormancy.days} days with no transaction` : "Off"}
          </Link>
        )}
      </div>

      <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={shown} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={TH}>Business</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Tier</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Wallet balance</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Setup</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Status</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {({ item }) => {
                    const r = item as unknown as ResellerRow;
                    return (
                      <DataTableRow key={r.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-gray-800 dark:text-white/90">
                          {r.business_name}
                          {r.contact_name && <p className="text-theme-xs font-normal text-gray-500 dark:text-gray-400">{r.contact_name}</p>}
                          {r.kyc === "on_file" ? (
                            <p className="text-theme-xs font-normal text-success-600 dark:text-success-400">KYC on file</p>
                          ) : r.kyc === "none" ? (
                            <span title={r.internal_reason ?? undefined}>
                              <Tag severity="warn" className="mt-1">Internal · No KYC on file</Tag>
                            </span>
                          ) : (
                            <p className="text-theme-xs font-normal text-ink-subtle">KYC outside the system</p>
                          )}
                        </DataTableCell>
                        <DataTableCell className={TD}>
                          {r.tier_name ? (
                            <span>
                              {r.tier_name} <span className="text-theme-xs text-ink-subtle">(+{r.markup_percent}%)</span>
                            </span>
                          ) : (
                            <span className="text-ink-subtle">— no tier —</span>
                          )}
                          {r.pending_tier_change && (
                            <p className="text-theme-xs text-ink-subtle">
                              → {r.pending_tier_change.to_tier_name} from {formatTierDate(r.pending_tier_change.effective_on)}
                            </p>
                          )}
                        </DataTableCell>
                        <DataTableCell className={TD}>{formatRm(r.wallet_balance_sen)}</DataTableCell>
                        <DataTableCell className={TD}>
                          <ReadinessCell readiness={r.readiness} />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4">
                          <ResellerStatusCell reseller={r} />
                          {!r.rebate_eligible && <p className="mt-1 text-theme-xs text-ink-subtle">rebate off</p>}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4">
                          <div className="flex flex-wrap gap-1.5">
                            <Button size="small" variant="outlined" onClick={() => setWalletTarget(r)}>
                              Wallet
                            </Button>
                            <Button size="small" variant="outlined" onClick={() => setApiKeysTarget(r)}>
                              API Keys
                            </Button>
                            <Button size="small" variant="outlined" onClick={() => setWebhookTarget(r)}>
                              Webhook
                            </Button>
                            <Button size="small" variant="outlined" onClick={() => setWhatsAppGroupsTarget(r)}>
                              WhatsApp Groups
                            </Button>
                            <Button size="small" variant="outlined" onClick={() => setPortalUsersTarget(r)}>
                              Portal Users
                            </Button>
                            <Button size="small" variant="outlined" onClick={() => { setEditing(r); setFormOpen(true); }}>
                              Edit
                            </Button>
                            <Button
                              size="small"
                              variant="outlined"
                              onClick={() => {
                                setTierTarget(r);
                                setTierSelectValue(r.reseller_tier_id ? String(r.reseller_tier_id) : "");
                              }}
                            >
                              Change Tier
                            </Button>
                            <Button
                              size="small"
                              variant="outlined"
                              disabled={busy === r.id}
                              onClick={() =>
                                r.is_active
                                  ? setStatusTarget(r)
                                  : guard(r.id, async () => {
                                      await updateResellerStatus(r.id, true);
                                      await refresh();
                                    }, "Reseller activated")
                              }
                            >
                              {r.is_active ? "Deactivate" : "Activate"}
                            </Button>
                            <Button size="small" variant="outlined" onClick={() => setRebateTarget(r)}>
                              Rebate
                            </Button>
                            <Button size="small" variant="outlined" severity="danger" onClick={() => setCloseTarget(r)}>
                              Close account
                            </Button>
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
        </div>
        {resellers.length === 0 && <p className="p-6 text-center text-sm text-gray-500 dark:text-gray-400">No resellers yet.</p>}
      </div>

      {/* Wallet tiers */}
      <div className="mt-10">
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-base font-semibold text-gray-800 dark:text-white/90">Wallet tiers</h2>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              Fee-less prepaid-wallet tiers (ADR-073). Markup % is applied over supplier cost price on every wallet
              order. A tier&apos;s markup is fixed once it exists, and moving a reseller to another tier takes effect
              on the 1st (ADR-139).
            </p>
          </div>
          <Button size="small" onClick={() => { setEditingTier(null); setTierFormOpen(true); }}>
            <PlusIcon />
            Add Tier
          </Button>
        </div>

        <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
          <div className="max-w-full overflow-x-auto">
            <DataTable data={tiers} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className={TH}>Name</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Markup %</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Resellers</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Active</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Price List</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Actions</DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                    {({ item }) => {
                      const t = item as unknown as ResellerTier;
                      return (
                        <DataTableRow key={t.id}>
                          <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-gray-800 dark:text-white/90">{t.name}</DataTableCell>
                          <DataTableCell className={TD}>{t.markup_percent}%</DataTableCell>
                          <DataTableCell className={TD}>{t.resellers_count}</DataTableCell>
                          <DataTableCell className="px-5 py-4">
                            <Tag severity={t.is_active ? "success" : "secondary"}>{t.is_active ? "yes" : "no"}</Tag>
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4">
                            <Tag severity={t.show_on_price_list ? "success" : "secondary"}>{t.show_on_price_list ? "shown" : "hidden"}</Tag>
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4">
                            <div className="flex gap-1.5">
                              <Button size="small" variant="outlined" onClick={() => { setEditingTier(t); setTierFormOpen(true); }}>
                                Edit
                              </Button>
                              <Button size="small" variant="outlined" severity="danger" onClick={() => setDeleteTierTarget(t)}>
                                Delete
                              </Button>
                            </div>
                          </DataTableCell>
                        </DataTableRow>
                      );
                    }}
                  </DataTableTBody>
                </DataTableTable>
              </DataTableTableContainer>
            </DataTable>
          </div>
          {tiers.length === 0 && <p className="p-6 text-center text-sm text-gray-500 dark:text-gray-400">No tiers yet.</p>}
        </div>
      </div>

      {walletTarget && (
        <ResellerWalletModal
          isOpen={walletTarget !== null}
          onClose={() => setWalletTarget(null)}
          reseller={walletTarget}
          onCredited={() => refresh()}
        />
      )}

      {apiKeysTarget && (
        <ResellerApiKeysModal
          isOpen={apiKeysTarget !== null}
          onClose={() => setApiKeysTarget(null)}
          reseller={apiKeysTarget}
        />
      )}

      {webhookTarget && (
        <ResellerWebhookModal
          isOpen={webhookTarget !== null}
          onClose={() => setWebhookTarget(null)}
          reseller={webhookTarget}
        />
      )}

      {whatsAppGroupsTarget && (
        <ResellerWhatsAppGroupsModal
          isOpen={whatsAppGroupsTarget !== null}
          onClose={() => setWhatsAppGroupsTarget(null)}
          reseller={whatsAppGroupsTarget}
        />
      )}

      {portalUsersTarget && (
        <ResellerPortalUsersModal
          isOpen={portalUsersTarget !== null}
          onClose={() => setPortalUsersTarget(null)}
          reseller={portalUsersTarget}
        />
      )}

      <ResellerFormModal
        isOpen={formOpen}
        onClose={() => { setFormOpen(false); setEditing(null); setInternalForm(false); }}
        onSubmit={editing ? handleUpdate : handleCreate}
        editing={editing}
        tiers={tiers}
        internal={internalForm}
      />

      <InviteApplicantModal
        isOpen={inviteOpen}
        onClose={() => setInviteOpen(false)}
        onInvited={(application) => {
          setInviteOpen(false);
          notify.success(`Invite sent to ${application.email}`);
          router.push(`/admin/applications?application=${application.id}`);
        }}
      />

      <ResellerTierFormModal
        isOpen={tierFormOpen}
        onClose={() => { setTierFormOpen(false); setEditingTier(null); }}
        editing={editingTier}
        onSubmit={async (values) => {
          if (editingTier) {
            await updateResellerTier(editingTier.id, values);
            notify.success("Tier updated");
          } else {
            await createResellerTier(values);
            notify.success("Tier created");
          }
          setTierFormOpen(false);
          setEditingTier(null);
          await refresh();
        }}
      />

      {/* Deactivate confirm */}
      <Dialog open={statusTarget !== null} onOpenChange={(e) => !e.value && setStatusTarget(null)}>
        <DialogPortal>
          <DialogBackdrop />
          <DialogPositioner>
            <DialogPopup>
              <DialogHeader>
                <DialogTitle>Deactivate {statusTarget?.business_name}?</DialogTitle>
              </DialogHeader>
              <DialogContent>
                <p className="text-sm text-gray-600 dark:text-gray-300">
                  This reseller can&apos;t place new orders on either channel. The wallet balance stays untouched and
                  refundable.
                </p>
              </DialogContent>
              <DialogFooter>
                <Button variant="outlined" onClick={() => setStatusTarget(null)}>Cancel</Button>
                <Button
                  severity="danger"
                  disabled={busy === statusTarget?.id}
                  onClick={() =>
                    statusTarget &&
                    guard(statusTarget.id, async () => {
                      await updateResellerStatus(statusTarget.id, false);
                      setStatusTarget(null);
                      await refresh();
                    }, "Reseller deactivated")
                  }
                >
                  Deactivate
                </Button>
              </DialogFooter>
            </DialogPopup>
          </DialogPositioner>
        </DialogPortal>
      </Dialog>

      {/* Change tier — direct FK swap, no billing cycle/history (ADR-073 decision 1) */}
      <Dialog open={tierTarget !== null} onOpenChange={(e) => !e.value && setTierTarget(null)}>
        <DialogPortal>
          <DialogBackdrop />
          <DialogPositioner>
            <DialogPopup>
              <DialogHeader>
                <DialogTitle>Change tier — {tierTarget?.business_name}</DialogTitle>
              </DialogHeader>
              <DialogContent>
                <Label htmlFor="reseller_tier_select">Wallet tier</Label>
                <SimpleSelect
                  options={[
                    { value: "", label: "— No tier —" },
                    ...tiers
                      .filter((t) => t.is_active || String(t.id) === tierSelectValue)
                      .map((t) => ({ value: String(t.id), label: `${t.name} (+${t.markup_percent}% over cost)` })),
                  ]}
                  value={tierSelectValue}
                  onChange={setTierSelectValue}
                />
                <p className="mt-2 text-theme-xs text-gray-500 dark:text-gray-400">
                  {tierTarget?.reseller_tier_id
                    ? `Takes effect on ${formatTierDate(nextFirstInKL())} (Malaysia time), so a month is priced and rewarded on one tier. Until then the current tier's prices apply. Choosing the current tier cancels a waiting change.`
                    : "Takes effect immediately on the reseller's next wallet order."}
                </p>
              </DialogContent>
              <DialogFooter>
                <Button variant="outlined" onClick={() => setTierTarget(null)}>Cancel</Button>
                <Button
                  disabled={busy === tierTarget?.id || tierSelectValue === ""}
                  onClick={() =>
                    tierTarget &&
                    guard(tierTarget.id, async () => {
                      await assignResellerTier(tierTarget.id, Number(tierSelectValue));
                      setTierTarget(null);
                      await refresh();
                    }, "Tier saved")
                  }
                >
                  Apply
                </Button>
              </DialogFooter>
            </DialogPopup>
          </DialogPositioner>
        </DialogPortal>
      </Dialog>

      {closeTarget && (
        <ResellerCloseModal
          isOpen={closeTarget !== null}
          onClose={() => setCloseTarget(null)}
          reseller={closeTarget}
          onClosed={() => {
            setCloseTarget(null);
            refresh();
          }}
        />
      )}

      {rebateTarget && (
        <ResellerRebateEligibilityModal
          isOpen={rebateTarget !== null}
          onClose={() => setRebateTarget(null)}
          reseller={rebateTarget}
          onChanged={() => {
            setRebateTarget(null);
            refresh();
          }}
        />
      )}

      {/* Delete tier confirm */}
      <Dialog open={deleteTierTarget !== null} onOpenChange={(e) => !e.value && setDeleteTierTarget(null)}>
        <DialogPortal>
          <DialogBackdrop />
          <DialogPositioner>
            <DialogPopup>
              <DialogHeader>
                <DialogTitle>Delete tier {deleteTierTarget?.name}?</DialogTitle>
              </DialogHeader>
              <DialogContent>
                <p className="text-sm text-gray-600 dark:text-gray-300">
                  Soft-delete. Blocked if any reseller is currently assigned to this tier.
                </p>
              </DialogContent>
              <DialogFooter>
                <Button variant="outlined" onClick={() => setDeleteTierTarget(null)}>Cancel</Button>
                <Button
                  severity="danger"
                  disabled={busy === deleteTierTarget?.id}
                  onClick={() =>
                    deleteTierTarget &&
                    guard(deleteTierTarget.id, async () => {
                      await deleteResellerTier(deleteTierTarget.id);
                      setDeleteTierTarget(null);
                      await refresh();
                    })
                  }
                >
                  Delete
                </Button>
              </DialogFooter>
            </DialogPopup>
          </DialogPositioner>
        </DialogPortal>
      </Dialog>
    </div>
  );
}
