"use client";

import React, { useState } from "react";
import Modal from "@/components/common/Modal";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { SimpleSelect } from "@/components/ui/select";
import { Button } from "@/components/ui/button";
import ConfirmModal from "@/components/common/ConfirmModal";
import { useConfirm } from "@/components/common/useConfirm";
import { StatusText } from "@/components/orders/StatusText";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  addAffiliateUser,
  assignAffiliateTier,
  chargeAffiliateTierFee,
  getAffiliate,
  impersonateAffiliate,
  reactivateAffiliateSubscription,
  recheckAffiliateDomain,
  type AffiliateDomainRow,
  approveAffiliateDomainPayments,
  removeAffiliateDomain,
  releaseAffiliateUserHold,
  resendAffiliateInvite,
  type AffiliateDetail,
  type AffiliateDomainStatus,
  type AffiliateSubscriptionStatus,
  type AffiliateTier,
} from "@/lib/affiliates";
import { formatDateTime } from "@/lib/datetime";
import { formatRm } from "@/lib/money";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  detail: AffiliateDetail;
  tiers: AffiliateTier[];
  onChanged: (detail: AffiliateDetail) => void;
  onRefresh: () => void;
}

const SUBSCRIPTION: Record<AffiliateSubscriptionStatus, { severity: string; label: string }> = {
  active: { severity: "success", label: "Active" },
  grace: { severity: "warn", label: "Fee overdue" },
  lapsed: { severity: "danger", label: "Lapsed" },
};

const DOMAIN: Record<AffiliateDomainStatus, { severity: string; label: string }> = {
  active: { severity: "success", label: "Working" },
  pending: { severity: "warn", label: "Not verified yet" },
  failed: { severity: "danger", label: "Failed" },
  suspended: { severity: "secondary", label: "Suspended" },
};

function Body({ detail, tiers, onChanged, onRefresh, onClose }: Omit<Props, "isOpen">) {
  const r = detail.affiliate;
  const sub = r.subscription;

  const [busy, setBusy] = useState<string | null>(null);
  const { ask, confirmDialog } = useConfirm();
  const [approval, setApproval] = useState<{ domain: AffiliateDomainRow; approved: boolean } | null>(null);

  const fee = sub?.monthly_fee_sen ?? 0;
  const short = r.earnings_balance_sen < fee;

  const [tierId, setTierId] = useState<string>(sub ? String(sub.tier_id) : "");
  const [tierNote, setTierNote] = useState("");

  const [newUserName, setNewUserName] = useState("");
  const [newUserEmail, setNewUserEmail] = useState("");

  const [impersonateReason, setImpersonateReason] = useState("");

  async function run(key: string, fn: () => Promise<void>, opts?: { success?: string; sticky?: boolean }) {
    setBusy(key);
    try {
      await fn();
      if (opts?.success) notify.success(opts.success);
    } catch (err) {
      if (opts?.sticky) {
        notify.stickyError("Action failed", err instanceof ApiError ? err.message : "Something went wrong.");
      } else {
        notify.error(err instanceof ApiError ? err.message : "Something went wrong.");
      }
    } finally {
      setBusy(null);
    }
  }

  const tierOptions = tiers
    .filter((t) => t.is_active || String(t.id) === tierId)
    .map((t) => ({ value: String(t.id), label: `${t.name} (${formatRm(t.monthly_fee_sen)}/mo, +${t.markup_percent}%)` }));

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-3 text-theme-sm sm:grid-cols-4">
        <div>
          <p className="text-theme-xs text-ink-muted">Status</p>
          <StatusText severity={r.status === "active" ? "success" : "secondary"}>{r.status === "active" ? "Active" : "Inactive"}</StatusText>
        </div>
        <div>
          <p className="text-theme-xs text-ink-muted">Earnings balance</p>
          <p className="font-semibold text-ink">{formatRm(r.earnings_balance_sen)}</p>
        </div>
        <div>
          <p className="text-theme-xs text-ink-muted">Orders</p>
          <p className="font-semibold text-ink">{r.orders_count}</p>
        </div>
        <div>
          <p className="text-theme-xs text-ink-muted">Markup %</p>
          <p className="font-semibold text-ink">
            {r.is_owned ? "None (owned brand)" : r.markup_pct}
            {!r.is_owned && r.max_markup_pct ? ` / ${r.max_markup_pct} max` : ""}
          </p>
        </div>
      </div>

      {/* Affiliate-tier subscription — an owned brand has none (ADR-061 2026-10-30 addendum) */}
      {r.is_owned ? (
        <section className="rounded-lg border border-border p-4">
          <h3 className="mb-2 text-sm font-semibold text-ink">Pricing</h3>
          <p className="text-theme-xs text-ink-muted">
            Our own brand: it prices as the platform, with no tier and no markup of its own. Every margin is platform profit.
          </p>
        </section>
      ) : (
        <section className="rounded-lg border border-border p-4">
          <div className="mb-3 flex items-center justify-between">
            <h3 className="text-sm font-semibold text-ink">Affiliate tier</h3>
            {sub && <StatusText severity={SUBSCRIPTION[sub.status].severity}>{SUBSCRIPTION[sub.status].label}</StatusText>}
          </div>

          {sub ? (
            <div className="mb-3 grid grid-cols-2 gap-2 text-theme-xs text-ink-muted sm:grid-cols-4">
              <div><span className="text-ink-subtle">Tier</span><br />{sub.tier_name ?? "—"}</div>
              <div><span className="text-ink-subtle">Fee</span><br />{formatRm(sub.monthly_fee_sen)}/mo</div>
              <div><span className="text-ink-subtle">Next charge</span><br />{formatDateTime(sub.next_charge_at)}</div>
              <div><span className="text-ink-subtle">Pay before</span><br />{formatDateTime(sub.grace_until)}</div>
            </div>
          ) : (
            <p className="mb-3 text-theme-xs text-ink-muted">
              No tier, so this affiliate buys at our standard selling price.
            </p>
          )}

          <div className="flex flex-wrap items-end gap-3">
            <div className="min-w-56 flex-1">
              <Label htmlFor="tier_select">{sub ? "Change tier" : "Assign tier"}</Label>
              <SimpleSelect options={tierOptions} value={tierId} onChange={setTierId} />
            </div>
            <div className="min-w-40 flex-1">
              <Label htmlFor="tier_note">Note (optional)</Label>
              <Input id="tier_note" value={tierNote} onChange={(e) => setTierNote(e.target.value)} />
            </div>
            <Button
              type="button"
              disabled={busy !== null || tierId === "" || (sub !== null && String(sub.tier_id) === tierId)}
              onClick={() =>
                run("assign", async () => {
                  const d = await assignAffiliateTier(r.id, Number(tierId), tierNote || null);
                  setTierNote("");
                  onChanged(d);
                }, { success: "Tier updated", sticky: true })
              }
            >
              {busy === "assign" ? "Saving…" : "Apply tier"}
            </Button>
          </div>

          {sub && (
            <div className="mt-3 flex flex-wrap gap-2">
              <Button
                type="button"
                size="small"
                variant="outlined"
                disabled={busy !== null}
                onClick={() => ask({
                  title: `Charge ${r.business_name} now?`,
                  body: short ? (
                    <p className="text-danger-ink">
                      The earnings balance is {formatRm(r.earnings_balance_sen)}, less than the {formatRm(fee)} fee. If this
                      month&apos;s fee is not paid yet, nothing is taken, the fee is marked overdue, and the tier lapses if it stays unpaid.
                    </p>
                  ) : (
                    `Takes the ${formatRm(fee)} monthly fee from their earnings balance of ${formatRm(r.earnings_balance_sen)}. Nothing is taken if this month's fee is already paid.`
                  ),
                  confirmLabel: short ? "Try anyway" : "Charge fee",
                  danger: short,
                  onConfirm: () => run("charge", async () => {
                    const d = await chargeAffiliateTierFee(r.id);
                    onChanged(d);
                    // Short earnings still answer 200: no debit, the cycle goes to grace.
                    // Only an advanced next_charge_at means the fee was debited.
                    if (d.affiliate.subscription?.next_charge_at !== sub.next_charge_at) {
                      notify.success("Tier fee charged");
                    } else {
                      const now = d.affiliate.subscription?.status;
                      notify.warn("Fee not charged", `The earnings are too low, or this month's fee is already paid. Now: ${now ? SUBSCRIPTION[now].label : "no tier"}.`);
                    }
                  }, { sticky: true }),
                })}
              >
                {busy === "charge" ? "Charging…" : "Charge fee now"}
              </Button>
              {sub.status !== "active" && (
                <Button
                  type="button"
                  size="small"
                  variant="outlined"
                  disabled={busy !== null}
                  onClick={() =>
                    run("reactivate", async () => {
                      const d = await reactivateAffiliateSubscription(r.id);
                      onChanged(d);
                    }, { success: "Subscription reactivated", sticky: true })
                  }
                >
                  {busy === "reactivate" ? "…" : "Reactivate"}
                </Button>
              )}
            </div>
          )}
        </section>
      )}

      {/* Portal users */}
      <section className="rounded-lg border border-border p-4">
        <h3 className="mb-3 text-sm font-semibold text-ink">Portal users</h3>
        <ul className="mb-4 divide-y divide-border">
          {detail.users.map((u) => (
            <li key={u.id} className="flex flex-wrap items-center justify-between gap-3 py-3 text-theme-sm">
              <div className="min-w-0 break-words">
                <p className="font-medium text-ink">{u.name}</p>
                <p className="text-theme-xs text-ink-muted">{u.email}</p>
                {u.actions_held_until && (
                  <p className="text-theme-xs text-warning-ink">
                    Password reset: bank changes wait until {formatDateTime(u.actions_held_until)}. End it early only after
                    they confirm on their registered WhatsApp number.
                  </p>
                )}
              </div>
              <div className="flex items-center gap-2">
                <StatusText severity={u.invite_pending ? "warn" : "success"}>{u.invite_pending ? "Invite pending" : "Active"}</StatusText>
                {u.actions_held_until && (
                  <Button
                    type="button"
                    size="small"
                    variant="outlined"
                    disabled={busy !== null}
                    onClick={() =>
                      run(`release-${u.id}`, async () => {
                        notify.success((await releaseAffiliateUserHold(r.id, u.id)).message);
                        onChanged(await getAffiliate(r.id));
                      })
                    }
                  >
                    End the wait
                  </Button>
                )}
                {/* ADR-058 2026-11-12 addendum: the invite until a password is set, a reset link after. */}
                {u.is_active && (
                  <Button
                    type="button"
                    size="small"
                    variant="outlined"
                    disabled={busy !== null}
                    onClick={() =>
                      run(`resend-${u.id}`, async () => {
                        notify.success((await resendAffiliateInvite(r.id, u.id)).message);
                      })
                    }
                  >
                    {u.invite_pending ? "Resend invite" : "Send password reset"}
                  </Button>
                )}
              </div>
            </li>
          ))}
        </ul>

        <div className="flex flex-wrap items-end gap-3">
          <div className="min-w-40 flex-1">
            <Label htmlFor="new_user_name">Name</Label>
            <Input id="new_user_name" value={newUserName} onChange={(e) => setNewUserName(e.target.value)} />
          </div>
          <div className="min-w-48 flex-1">
            <Label htmlFor="new_user_email">Email</Label>
            <Input id="new_user_email" type="email" value={newUserEmail} onChange={(e) => setNewUserEmail(e.target.value)} />
          </div>
          <Button
            type="button"
            disabled={busy !== null || !newUserName || !newUserEmail}
            onClick={() =>
              run("add-user", async () => {
                const d = await addAffiliateUser(r.id, { name: newUserName, email: newUserEmail });
                setNewUserName("");
                setNewUserEmail("");
                onChanged(d);
              }, { success: "User added, set-password invite sent" })
            }
          >
            {busy === "add-user" ? "Adding…" : "Add user"}
          </Button>
        </div>
      </section>

      {/* Custom domains — ADR-060 PR-5 break-glass. Read-only list + two
          actions; the affiliate self-serves adds from their own portal. */}
      <section className="rounded-lg border border-border p-4">
        <h3 className="mb-1 text-sm font-semibold text-ink">Custom domains</h3>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Affiliates add and verify domains themselves in their portal. Use these controls only to
          unstick a domain or remove one on request.
        </p>
        {detail.domains.length === 0 ? (
          <p className="text-theme-xs text-ink-muted">No custom domains.</p>
        ) : (
          <ul className="divide-y divide-border">
            {detail.domains.map((d) => (
              <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 py-3 text-theme-sm">
                <div className="min-w-0">
                  <p className="break-words font-medium text-ink">
                    {d.hostname}
                    {d.is_primary && <span className="ml-2 text-theme-xs text-cyan-ink">Main address</span>}
                    {d.redirects_to && <span className="ml-2 text-theme-xs text-ink-muted">redirects to {d.redirects_to}</span>}
                  </p>
                  <p className="text-theme-xs text-ink-muted">
                    Checked {formatDateTime(d.last_checked_at)}
                    {d.last_error ? ` · ${d.last_error}` : ""}
                    {!d.provider_managed ? " · set up by us" : ""}
                  </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <StatusText severity={DOMAIN[d.status].severity}>{DOMAIN[d.status].label}</StatusText>
                  {/* A www redirect takes no payments, so it has nothing to approve (ADR-060 second 2026-10-30 addendum). */}
                  {!d.redirects_to && (
                    <>
                      <StatusText severity={d.payments_approved ? "success" : "warn"}>
                        {d.payments_approved ? "Payments on" : "Payments off"}
                      </StatusText>
                      <Button
                        type="button"
                        size="small"
                        variant="outlined"
                        disabled={busy !== null}
                        onClick={() => setApproval({ domain: d, approved: !d.payments_approved })}
                      >
                        {d.payments_approved ? "Stop payments" : "Approve payments"}
                      </Button>
                    </>
                  )}
                  {d.provider_managed && (
                    <>
                      <Button
                        type="button"
                        size="small"
                        variant="outlined"
                        disabled={busy !== null}
                        onClick={() =>
                          run(`domain-recheck-${d.id}`, async () => {
                            const detail2 = await recheckAffiliateDomain(r.id, d.id);
                            onChanged(detail2);
                          }, { success: `Checked ${d.hostname}` })
                        }
                      >
                        {busy === `domain-recheck-${d.id}` ? "…" : "Check again"}
                      </Button>
                      <Button
                        type="button"
                        size="small"
                        variant="outlined"
                        severity="danger"
                        disabled={busy !== null}
                        onClick={() =>
                          ask({
                            title: `Remove ${d.hostname}?`,
                            body: "Customers can no longer open the storefront at this address. The affiliate has to add and verify it again to bring it back.",
                            confirmLabel: "Remove domain",
                            danger: true,
                            onConfirm: () =>
                              run(`domain-remove-${d.id}`, async () => {
                                onChanged(await removeAffiliateDomain(r.id, d.id));
                              }, { success: `Removed ${d.hostname}` }),
                          })
                        }
                      >
                        {busy === `domain-remove-${d.id}` ? "…" : "Remove"}
                      </Button>
                    </>
                  )}
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>

      {/* Impersonation */}
      <section className="rounded-lg border border-border p-4">
        <h3 className="mb-1 text-sm font-semibold text-ink">Impersonate</h3>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Opens the affiliate&apos;s partner portal in a new tab, signed in as one of their users, for up to 60 minutes.
          Your name is recorded, and you cannot change their bank account. End the session from the banner in the portal, or from the list at the bottom of the
          Affiliates page.
        </p>
        <div className="flex flex-wrap items-end gap-3">
          <div className="min-w-56 flex-1">
            <Label htmlFor="imp_reason">Reason (optional)</Label>
            <Input id="imp_reason" value={impersonateReason} onChange={(e) => setImpersonateReason(e.target.value)} />
          </div>
          <Button
            type="button"
            disabled={busy !== null || r.status !== "active"}
            onClick={() =>
              run("impersonate", async () => {
                const res = await impersonateAffiliate(r.id, impersonateReason || null);
                setImpersonateReason("");
                // ADR-059 59c: open the portal directly, carrying the
                // minted token in the URL *hash* (never a query string —
                // it stays out of server logs and the Referer header).
                // The portal's /impersonate page consumes it.
                window.open(
                  `${res.portal_url}/impersonate#token=${encodeURIComponent(res.token)}`,
                  "_blank",
                  "noopener",
                );
                notify.success("Impersonation started", `Session #${res.session_id} as ${res.acting_as.email} (expires ${formatDateTime(res.expires_at)}).`);
                onRefresh();
              })
            }
          >
            {busy === "impersonate" ? "Starting…" : "Start impersonation"}
          </Button>
        </div>
      </section>

      {/* Tier change history */}
      {detail.tier_changes.length > 0 && (
        <section className="rounded-lg border border-border p-4">
          <h3 className="mb-3 text-sm font-semibold text-ink">Tier change history</h3>
          <ul className="space-y-2 text-theme-xs text-ink-muted">
            {detail.tier_changes.map((c) => (
              <li key={c.id}>
                {formatDateTime(c.created_at)}: {c.from_tier ?? "none"} → {c.to_tier ?? "none"}
                {c.admin ? ` by ${c.admin}` : ""}
                {c.note ? ` (${c.note})` : ""}
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className="flex justify-end">
        <Button type="button" variant="outlined" onClick={onClose}>
          Close
        </Button>
      </div>

      {/* ADR-131 decision 21: approving takes CHIP's written approval first; revoking stops new payments. */}
      <ConfirmModal
        open={approval !== null}
        onClose={() => setApproval(null)}
        title={approval?.approved ? "Approve payments?" : "Stop payments?"}
        confirmLabel={approval?.approved ? "Approve payments" : "Stop payments"}
        danger={approval?.approved === false}
        disabled={busy !== null}
        onConfirm={() => {
          if (!approval) return;
          const { domain, approved } = approval;
          void run(`domain-approval-${domain.id}`, async () => {
            onChanged(await approveAffiliateDomainPayments(r.id, domain.id, approved));
            setApproval(null);
          }, { success: approved ? `Payments approved for ${domain.hostname}` : `Payments stopped for ${domain.hostname}`, sticky: true });
        }}
      >
        <p className="text-sm text-ink-muted">
          {approval?.approved
            ? `Only approve after CHIP has approved this domain in writing. Customers on ${approval.domain.hostname} can then pay.`
            : `Customers on ${approval?.domain.hostname} can no longer start a payment. A payment link already made still works until it expires.`}
        </p>
      </ConfirmModal>

      {confirmDialog}
    </div>
  );
}

export default function AffiliateDetailModal({ isOpen, onClose, detail, tiers, onChanged, onRefresh }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title={detail.affiliate.business_name} size="3xl">
      {isOpen && (
        <Body detail={detail} tiers={tiers} onChanged={onChanged} onRefresh={onRefresh} onClose={onClose} />
      )}
    </Modal>
  );
}
