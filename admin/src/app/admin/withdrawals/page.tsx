"use client";

/**
 * WTH-1..5 — reviews the monthly payout tickets the platform opens for
 * affiliates (ADR-132). The platform owner no
 * longer withdraws here (ADR-083 2026-10-10 addendum, decision 17): money
 * leaving to a director is an Envelope Ledger repayment or dividend.
 * Maker-checker (WTH-5) is enforced server-side; this page just surfaces
 * whatever error the API returns if a below-permission action is tried.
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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import Link from "next/link";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type Withdrawal,
  type WithdrawalIndexResponse,
  type PayoutSkip,
  getPayoutRun,
  listWithdrawals,
  approveWithdrawal,
  rejectWithdrawal,
  downloadWithdrawalProof,
  downloadWithdrawalStatement,
} from "@/lib/withdrawals";
import { DownloadMenu } from "@/components/ui/download-menu";
import CompleteWithdrawalModal from "@/components/withdrawals/CompleteWithdrawalModal";
import { formatRm } from "@/lib/money";

const STAT_CARDS: { key: keyof WithdrawalIndexResponse["stats"]; label: string }[] = [
  { key: "pending", label: "Pending" },
  { key: "approved", label: "Approved" },
  { key: "completed", label: "Completed" },
  { key: "rejected", label: "Rejected" },
];

const SKIP_LABEL: Record<PayoutSkip, string> = {
  no_bank: "Needs bank details",
  below_min: "Below RM 10 after the money kept back",
  open_ticket: "Earlier ticket still Pending",
};

export default function WithdrawalsPage() {
  const router = useRouter();
  // Read in an effect, not render body — see UserDropdown.tsx for why.
  const session = useClientSession();

  const [actingOnId, setActingOnId] = useState<number | null>(null);
  const [thisMonthOnly, setThisMonthOnly] = useState(false);
  const [completing, setCompleting] = useState<Withdrawal | null>(null);

  // The list and the payout worklist load together, so they always describe the same moment.
  const list = useListQuery(session ? "withdrawals" : null, async () => {
    const [withdrawals, worklist] = await Promise.all([listWithdrawals(), getPayoutRun()]);
    return { withdrawals, worklist };
  });
  const data = list.data?.withdrawals ?? null;
  const run = list.data?.worklist ?? null;
  const error = listErrorMessage(list.error, "Could not load withdrawals.");
  const refresh = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleAction(
    action: typeof approveWithdrawal,
    withdrawal: Withdrawal,
    messages: { success: string; error: string },
  ) {
    if (!session) return;
    setActingOnId(withdrawal.id);

    try {
      await action(withdrawal.id);
      notify.success(messages.success);
    } catch (err) {
      notify.stickyError(messages.error, err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setActingOnId(null);
    }
    // Refresh after a failed action too — the list must always reflect the
    // server's true state, not a stale row the admin just tried (and failed)
    // to change.
    refresh();
  }

  const rows = (data?.withdrawals ?? []).filter((w) => !thisMonthOnly || w.payout_period === run?.period);

  const statusSeverity: Record<Withdrawal["status"], "warn" | "info" | "success" | "danger"> = {
    pending: "warn",
    approved: "info",
    completed: "success",
    rejected: "danger",
  };

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Withdrawals</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Payout tickets are opened automatically on the 1st of each month; transfer them by the 7th. Paying a director back, or a dividend, is recorded in the{" "}
          <Link href="/admin/accounting/envelopes" className="text-cyan-ink hover:underline">
            Envelope Ledger
          </Link>
          .
        </p>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {STAT_CARDS.map(({ key, label }) => (
          <div key={key} className="rounded-lg border border-border bg-surface shadow-xs p-4">
            <p className="text-theme-xs text-ink-muted">{label}</p>
            <p className="mt-1 text-lg font-semibold text-ink">
              {data?.stats[key]?.count ?? 0}
            </p>
            <p className="text-theme-xs text-ink-muted">
              {formatRm(data?.stats[key]?.total ?? 0)}
            </p>
          </div>
        ))}
      </div>

      {run && (run.skipped.length > 0 || run.stale_tickets.length > 0) && (
        <div className="mb-6 rounded-lg border border-warning-ink bg-warning-surface p-4 text-theme-sm">
          <p className="mb-2 font-medium text-ink">Needs attention ({run.period})</p>
          <ul className="flex flex-col gap-1 text-ink-muted">
            {run.stale_tickets.map((t) => (
              <li key={`t${t.id}`}>
                <Tag severity="danger">Stale</Tag> {t.name ?? `Affiliate #${t.affiliate_id}`}: ticket #{t.id} ({formatRm(t.amount)}, {t.payout_period}) is still Pending past the 7th. Approve it, or reject it to roll the
                amount into next month.
              </li>
            ))}
            {run.skipped.map((a) => (
              <li key={`a${a.affiliate_id}`}>
                <Tag severity="warn">No ticket</Tag> {a.name}: {SKIP_LABEL[a.skip]} (balance {formatRm(a.balance)}
                {a.reserve > 0 ? `, ${formatRm(a.reserve)} kept for tier fee` : ""}
                {a.held > 0 ? `, ${formatRm(a.held)} held for event promos` : ""}).
              </li>
            ))}
          </ul>
        </div>
      )}

      <div className="mb-3 flex justify-end">
        <Button size="small" variant={thisMonthOnly ? undefined : "outlined"} onClick={() => setThisMonthOnly((v) => !v)}>
          {thisMonthOnly ? "Showing this month" : "This month only"}
        </Button>
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={rows} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Affiliate</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Amount</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Bank Details</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const w = item as unknown as Withdrawal;

                    return (
                      <DataTableRow key={w.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {new Date(w.created_at).toLocaleString()}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink">
                          {w.owner.name ?? "—"}
                          {w.payout_period && <div className="text-theme-xs text-ink-muted">{w.payout_period}</div>}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                          {formatRm(w.amount)}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {w.bank_name} — {w.bank_account_no}
                          <br />
                          {w.bank_account_holder}
                          {w.bank_details_changed_since_last_approval && (
                            <div className="mt-1">
                              <Tag severity="danger">Bank details changed since last payout</Tag>
                            </div>
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={statusSeverity[w.status]}>
                            {w.status}
                          </Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex items-center gap-2">
                            {w.status === "pending" && (
                              <>
                                <Button size="small" disabled={actingOnId === w.id} onClick={() => handleAction(approveWithdrawal, w, { success: "Withdrawal approved", error: "Failed to approve withdrawal" })}>
                                  Approve
                                </Button>
                                <Button size="small" severity="danger" disabled={actingOnId === w.id} onClick={() => handleAction(rejectWithdrawal, w, { success: "Withdrawal rejected", error: "Failed to reject withdrawal" })}>
                                  Reject
                                </Button>
                              </>
                            )}
                            {w.status === "approved" && (
                              <Button size="small" variant="outlined" disabled={actingOnId === w.id} onClick={() => setCompleting(w)}>
                                Record payout
                              </Button>
                            )}
                            {w.status === "completed" && (
                              <div className="text-theme-xs text-ink-muted">
                                {w.transferred_on ? <>Paid {w.transferred_on}, ref {w.bank_reference}</> : "Paid"}
                                {w.proof_path && (
                                  <div>
                                    <Button size="small" variant="text" onClick={() => downloadWithdrawalProof(w).catch(() => notify.stickyError("Could not download the proof", "Try again."))}>
                                      Proof
                                    </Button>
                                  </div>
                                )}
                              </div>
                            )}
                            {w.status === "rejected" && (
                              <span className="text-ink-subtle">—</span>
                            )}
                            {w.payout_period && (
                              <DownloadMenu
                                label="Statement"
                                onError={(message) => notify.stickyError("Could not download the statement", message)}
                                items={[
                                  { label: "Statement (PDF)", onSelect: () => downloadWithdrawalStatement(w, "pdf") },
                                  { label: "Order details (CSV)", onSelect: () => downloadWithdrawalStatement(w, "csv") },
                                ]}
                              />
                            )}
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {rows.length === 0 && data !== null && (
            <p className="p-6 text-center text-sm text-ink-muted">No payout tickets yet.</p>
          )}
        </div>
      </div>

      <CompleteWithdrawalModal
        withdrawal={completing}
        onClose={() => setCompleting(null)}
        onCompleted={() => {
          setCompleting(null);
          refresh();
        }}
      />
    </div>
  );
}
