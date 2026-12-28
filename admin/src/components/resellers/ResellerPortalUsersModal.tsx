"use client";

/**
 * PR-G (ADR-072 decision 1 of the planning addendum): admin-triggered
 * portal-login invite for a Reseller (wallet) account — no self-serve
 * signup exists. Mirrors AffiliateDetailModal's "Portal users" section
 * (@/components/affiliates), reusing the same `AffiliateInviteService`/
 * `AffiliateUser` table underneath (this row's `owner_type='reseller'`).
 * A distinct modal rather than folded into ResellerWalletModal/
 * ResellerApiKeysModal, matching this screen's existing one-modal-per-
 * concern row-action pattern.
 */

import React, { useEffect, useState } from "react";
import Modal from "@/components/common/Modal";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { StatusText } from "@/components/orders/StatusText";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { notify } from "@/components/ui/toast";
import {
  getResellerDetail,
  addResellerUser,
  releaseResellerUserHold,
  resendResellerUserInvite,
  setResellerPortalOrdering,
  type ResellerRow,
  type ResellerUserRow,
} from "@/lib/resellers";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  reseller: ResellerRow;
  onChanged: () => void;
  /** Ordering in the portal is open for every reseller, so the early switch has nothing to do. */
  orderingOpen: boolean;
}

function Content({ reseller, onChanged, orderingOpen }: Omit<Props, "isOpen" | "onClose">) {
  const [users, setUsers] = useState<ResellerUserRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [pilot, setPilot] = useState(reseller.portal_ordering_pilot);

  const [newUserName, setNewUserName] = useState("");
  const [newUserEmail, setNewUserEmail] = useState("");

  const canOrder = orderingOpen || pilot;

  function refresh() {
    return getResellerDetail(reseller.id)
      .then((d) => setUsers(d.users))
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load portal users."));
  }

  useEffect(() => {
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reseller.id]);

  async function run(key: string, fn: () => Promise<void>, success?: string) {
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

  return (
    <div className="space-y-4">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <p className="text-theme-xs text-ink-muted">
        A portal user can sign in to the reseller portal to check the balance, top up, see past orders and manage API
        keys{canOrder ? ", and place orders" : ". They cannot place orders there yet"}.
      </p>

      {!orderingOpen && <div className="flex items-start justify-between gap-4 rounded-lg border border-border p-3">
        <div>
          <p className="text-theme-sm font-medium text-ink">Order in the portal early</p>
          <p className="text-theme-xs text-ink-muted">
            For this reseller only, before ordering opens for everyone in Settings → Resellers.
          </p>
        </div>
        <Switch
          checked={pilot}
          disabled={busy !== null}
          ariaLabel="Order in the portal early"
          onChange={(next) =>
            run("pilot", async () => {
              setPilot((await setResellerPortalOrdering(reseller.id, next)).portal_ordering_pilot);
              onChanged();
            }, next ? "This reseller can order in the portal" : "Early ordering turned off")
          }
        />
      </div>}

      <ul className="divide-y divide-border">
        {(users ?? []).map((u) => (
          <li key={u.id} className="flex flex-wrap items-center justify-between gap-3 py-3 text-theme-sm">
            <div className="min-w-0 break-words">
              <p className="font-medium text-ink">{u.name}</p>
              <p className="text-theme-xs text-ink-muted">
                {u.email} · last sign-in {formatDateTime(u.last_login_at)}
              </p>
              {u.actions_held_until && (
                <p className="text-theme-xs text-warning-ink">
                  Password reset: orders, new API keys and webhook changes wait until {formatDateTime(u.actions_held_until)}. End it early
                  only after they confirm on their registered WhatsApp number.
                </p>
              )}
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <StatusText severity={u.invite_pending ? "warn" : "success"}>{u.invite_pending ? "Invite pending" : "Active"}</StatusText>
              {u.actions_held_until && (
                <Button
                  type="button"
                  size="small"
                  variant="outlined"
                  disabled={busy !== null}
                  onClick={() =>
                    run(`release-${u.id}`, async () => {
                      notify.success((await releaseResellerUserHold(reseller.id, u.id)).message);
                      await refresh();
                    })
                  }
                >
                  {busy === `release-${u.id}` ? "…" : "End the wait"}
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
                      notify.success((await resendResellerUserInvite(reseller.id, u.id)).message);
                    })
                  }
                >
                  {busy === `resend-${u.id}` ? "…" : u.invite_pending ? "Resend invite" : "Send password reset"}
                </Button>
              )}
            </div>
          </li>
        ))}
        {users !== null && users.length === 0 && (
          <li className="py-4 text-center text-theme-sm text-ink-subtle">No portal users yet.</li>
        )}
      </ul>

      <div className="flex flex-wrap items-end gap-3 border-t border-border pt-4">
        <div className="min-w-40 flex-1">
          <Label htmlFor="new_reseller_user_name">Name</Label>
          <Input id="new_reseller_user_name" value={newUserName} onChange={(e) => setNewUserName(e.target.value)} />
        </div>
        <div className="min-w-48 flex-1">
          <Label htmlFor="new_reseller_user_email">Email</Label>
          <Input
            id="new_reseller_user_email"
            type="email"
            value={newUserEmail}
            onChange={(e) => setNewUserEmail(e.target.value)}
          />
        </div>
        <Button
          type="button"
          disabled={busy !== null || !newUserName || !newUserEmail}
          onClick={() =>
            run("add-user", async () => {
              const d = await addResellerUser(reseller.id, { name: newUserName, email: newUserEmail });
              setNewUserName("");
              setNewUserEmail("");
              setUsers(d.users);
            }, "User added, set-password invite sent")
          }
        >
          {busy === "add-user" ? "Adding…" : "Add user"}
        </Button>
      </div>
    </div>
  );
}

export default function ResellerPortalUsersModal({ isOpen, onClose, reseller, onChanged, orderingOpen }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title={<>Portal users: {reseller.business_name}</>} size="2xl">
      {isOpen && <Content key={reseller.id} reseller={reseller} onChanged={onChanged} orderingOpen={orderingOpen} />}
    </Modal>
  );
}
