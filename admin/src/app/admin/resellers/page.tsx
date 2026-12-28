"use client";

/**
 * ADR-072/073 PR-B — admin Reseller (prepaid-wallet) account management:
 * register account, assign tier, activate/deactivate + the wallet
 * tiers (`ResellerTiersSection`). super_admin tier, same as Affiliates.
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
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import ConfirmModal from "@/components/common/ConfirmModal";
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
  type ResellerRow,
  type TopupSummary,
  type ResellerTier,
} from "@/lib/resellers";
import ResellerFormModal, { type ResellerFormSubmitValues } from "@/components/resellers/ResellerFormModal";
import ResellerTiersSection from "@/components/resellers/ResellerTiersSection";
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
import { BalanceCell, ResellerTopupCards, TopupsCell } from "@/components/resellers/ResellerTopups";

type StatusFilter = "all" | "active" | "dormant" | "manual" | "onboarding";

const STATUS_FILTERS: { value: StatusFilter; label: string }[] = [
  { value: "all", label: "All statuses" },
  { value: "active", label: "Active" },
  { value: "dormant", label: "Deactivated for inactivity" },
  { value: "manual", label: "Deactivated by an admin" },
  { value: "onboarding", label: "Onboarding (not paid yet)" },
];

// ADR-133 2026-12-23 addendum, decision 11: a self-serve account not paid yet shows only under its own filter.
function matchesStatus(r: ResellerRow, f: StatusFilter): boolean {
  if (f === "onboarding" || r.onboarding) return f === "onboarding" && r.onboarding;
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
  const [statusTarget, setStatusTarget] = useState<ResellerRow | null>(null);
  const [closeTarget, setCloseTarget] = useState<ResellerRow | null>(null);
  const [rebateTarget, setRebateTarget] = useState<ResellerRow | null>(null);
  const [tierTarget, setTierTarget] = useState<ResellerRow | null>(null);
  const [tierSelectValue, setTierSelectValue] = useState<string>("");
  const [walletTarget, setWalletTarget] = useState<ResellerRow | null>(null);
  const [apiKeysTarget, setApiKeysTarget] = useState<ResellerRow | null>(null);
  const [webhookTarget, setWebhookTarget] = useState<ResellerRow | null>(null);
  const [whatsAppGroupsTarget, setWhatsAppGroupsTarget] = useState<ResellerRow | null>(null);
  const [portalUsersTarget, setPortalUsersTarget] = useState<ResellerRow | null>(null);
  // ADR-142 decisions 25–26: is auto-deactivation on, and the status filter.
  const [dormancy, setDormancy] = useState<{ enabled: boolean; days: number } | null>(null);
  const [topupSummary, setTopupSummary] = useState<TopupSummary | null>(null);
  const [statusFilter, setStatusFilter] = useState<StatusFilter>("all");

  function refresh() {
    return Promise.all([listResellers(), listResellerTiers()])
      .then(([r, ti]) => {
        setResellers(r.resellers);
        setDormancy(r.dormancy);
        setTopupSummary(r.topup_summary ?? null);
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
    return <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>;
  }

  if (!session || !resellers) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  const shown = resellers.filter((r) => matchesStatus(r, statusFilter));

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-ink">Resellers</h1>
          <p className="mt-1 text-sm text-ink-muted">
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
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>
      )}

      {topupSummary && <ResellerTopupCards summary={topupSummary} resellers={resellers} />}

      <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
        <SimpleSelect
          value={statusFilter}
          onChange={(v) => setStatusFilter(v as StatusFilter)}
          options={STATUS_FILTERS.map((o) =>
            o.value === "onboarding" ? { ...o, label: `${o.label} · ${resellers.filter((r) => r.onboarding).length}` } : o,
          )}
          className="w-60"
        />
        {dormancy && (
          <Link href="/admin/settings?tab=resellers" className="text-theme-xs text-ink-subtle hover:underline">
            Auto-deactivate: {dormancy.enabled ? `On · ${dormancy.days} days with no transaction` : "Off"}
          </Link>
        )}
      </div>

      <CardTable
        className="shadow-xs"
        headers={["Business", "Tier", "Wallet balance", "Top-ups", "Setup", "Status", "Actions"]}
        rows={shown}
        empty={resellers.length === 0 ? "No resellers yet." : undefined}
        cells={(r) => [
          [
            TD_STRONG,
            <>
              {r.business_name}
              {r.contact_name && <p className="text-theme-xs font-normal text-ink-muted">{r.contact_name}</p>}
              {r.kyc === "on_file" ? (
                <p className="text-theme-xs font-normal text-success-ink">KYC on file</p>
              ) : r.kyc === "none" ? (
                <span title={r.internal_reason ?? undefined}>
                  <Tag severity="warn" className="mt-1">Internal · No KYC on file</Tag>
                </span>
              ) : (
                <p className="text-theme-xs font-normal text-ink-subtle">KYC outside the system</p>
              )}
            </>,
          ],
          [
            TD,
            <>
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
            </>,
          ],
          [`${TD} whitespace-nowrap`, <BalanceCell key="balance" reseller={r} />],
          [`${TD} whitespace-nowrap`, <TopupsCell key="topups" topups={r.topups} />],
          [TD, <ReadinessCell key="setup" readiness={r.readiness} />],
          [
            "px-5 py-4",
            <>
              <ResellerStatusCell reseller={r} />
              {!r.rebate_eligible && <p className="mt-1 text-theme-xs text-ink-subtle">rebate off</p>}
            </>,
          ],
          [
            "px-5 py-4",
            <div key="actions" className="flex flex-wrap gap-1.5">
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
            </div>,
          ],
        ]}
      />

      <ResellerTiersSection tiers={tiers} busy={busy} guard={guard} onChanged={refresh} />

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
          onChanged={refresh}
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
            await updateResellerStatus(statusTarget.id, false);
            setStatusTarget(null);
            await refresh();
          }, "Reseller deactivated")
        }
      >
        <p className="text-sm text-ink-muted">
          This reseller can&apos;t place new orders on either channel. The wallet balance stays untouched and
          refundable.
        </p>
      </ConfirmModal>

      {/* Change tier — direct FK swap, no billing cycle/history (ADR-073 decision 1) */}
      <ConfirmModal
        open={tierTarget !== null}
        onClose={() => setTierTarget(null)}
        title={<>Change tier — {tierTarget?.business_name}</>}
        confirmLabel="Apply"
        disabled={busy === tierTarget?.id || tierSelectValue === ""}
        onConfirm={() =>
          tierTarget &&
          guard(tierTarget.id, async () => {
            await assignResellerTier(tierTarget.id, Number(tierSelectValue));
            setTierTarget(null);
            await refresh();
          }, "Tier saved")
        }
      >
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
        <p className="mt-2 text-theme-xs text-ink-muted">
          {tierTarget?.reseller_tier_id
            ? `Takes effect on ${formatTierDate(nextFirstInKL())} (Malaysia time), so a month is priced and rewarded on one tier. Until then the current tier's prices apply. Choosing the current tier cancels a waiting change.`
            : "Takes effect immediately on the reseller's next wallet order."}
        </p>
      </ConfirmModal>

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

    </div>
  );
}
