"use client";

/**
 * ADR-068 decisions 14/15 — the per-member detail. Reached by "View" on
 * the Members registry (list→detail, same as /admin/orders). Read-only:
 * the member's current state, its fee-payment history (each linked to
 * the ledger entry it booked), its self-serve checkout attempts
 * *including the pending/failed ones the flat registry can't show* (the
 * support gap this view exists for), its renewal-reminder emails (ADR-068
 * 2026-10-13 addendum), and a member-orders summary.
 *
 * ADR-038: PrimeReact-Tailwind only (Tag / DataTable), no old TailAdmin
 * primitives.
 */

import { useEffect, useState } from "react";
import { useParams, useRouter } from "next/navigation";
import Link from "next/link";
import { Tag } from "@/components/ui/tag";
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
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import {
  getMembershipDetail,
  formatMemberRm,
  formatMemberDate,
  type MembershipDetail,
  type MemberCheckoutAttemptStatus,
  type MemberReminderStatus,
} from "@/lib/membership";

const attemptSeverity: Record<MemberCheckoutAttemptStatus, "success" | "info" | "danger" | "secondary"> = {
  paid: "success",
  pending: "info",
  failed: "danger",
  expired: "secondary",
};

const reminderSeverity: Record<MemberReminderStatus, "success" | "info" | "danger" | "secondary"> = {
  sent: "success",
  queued: "info",
  failed: "danger",
  skipped: "secondary",
  expired: "secondary",
  unknown: "danger",
  superseded: "secondary",
};

const reminderKind = {
  before: "Email · before end (H-3)",
  after: "Email · after end (H+1)",
  final: "WhatsApp · day before end",
} as const;

const whatsappState = { on: "On", stopped: "Stopped", none: "Not opted in" } as const;

const BACK = (
  <Link href="/admin/membership" className="text-theme-sm text-cyan-ink hover:underline">
    ← Back to Membership
  </Link>
);

function StatCard({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="rounded-lg border border-border bg-surface shadow-xs p-4">
      <p className="text-theme-xs text-ink-muted">{label}</p>
      <div className="mt-1 text-sm font-medium text-ink">{children}</div>
    </div>
  );
}

export default function MemberDetailPage() {
  const router = useRouter();
  const params = useParams<{ id: string }>();
  const session = useClientSession();
  const id = Number(params.id);

  const [detail, setDetail] = useState<MembershipDetail | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!session || !Number.isFinite(id)) return;
    getMembershipDetail(id)
      .then(setDetail)
      .catch((err: unknown) => {
        if (err instanceof ApiError && err.status === 404) {
          setNotFound(true);
          return;
        }
        setError(err instanceof ApiError ? err.message : "Could not load this member.");
      });
  }, [session, id]);

  if (notFound) {
    return (
      <div>
        {BACK}
        <p className="mt-4 text-sm text-ink-muted">That member no longer exists.</p>
      </div>
    );
  }

  if (error) {
    return (
      <div>
        {BACK}
        <p className="mt-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      </div>
    );
  }

  if (!detail) {
    return (
      <div>
        {BACK}
        <p className="mt-4 text-sm text-ink-muted">Loading…</p>
      </div>
    );
  }

  const { member, fee_payments, checkout_attempts, reminders, orders_summary } = detail;

  return (
    <div>
      {BACK}

      <div className="mt-2 mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-ink">{member.email}</h1>
          <p className="mt-1 text-sm text-ink-muted">
            {member.brand_name ?? `brand #${member.affiliate_id}`} · member since {formatMemberDate(member.member_since)}
          </p>
        </div>
        <Tag severity={member.status === "active" ? "success" : "secondary"}>{member.status}</Tag>
      </div>

      {/* Current state */}
      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <StatCard label="Tier">{member.plan_name ?? `plan #${member.plan_id}`}</StatCard>
        <StatCard label="Quota Used">
          {formatMemberRm(member.quota_used_sen)} / {formatMemberRm(member.quota_total_sen)}
        </StatCard>
        <StatCard label="Cycle Started">{formatMemberDate(member.cycle_started_at)}</StatCard>
        <StatCard label="Renews / Expires">{formatMemberDate(member.expires_at)}</StatCard>
        <StatCard label="WhatsApp Reminder">{member.whatsapp_reminder ? whatsappState[member.whatsapp_reminder] : "—"}</StatCard>
      </div>

      {/* Fee Payments */}
      <section className="mb-6">
        <h2 className="mb-1 text-base font-semibold text-ink">Fee Payments</h2>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Every membership fee booked for this member — admin-recorded and self-serve alike. Each links to its
          <code className="mx-1 rounded bg-subtle px-1 py-0.5">ledger_entries</code> row.
        </p>
        <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
          <div className="max-w-full overflow-x-auto">
            <DataTable data={fee_payments} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-border">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Tier</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Amount</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Source</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Reason</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Ledger #</DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-border">
                    {({ item }) => {
                      const f = item as unknown as MembershipDetail["fee_payments"][number];
                      return (
                        <DataTableRow key={f.id}>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatMemberDate(f.date)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{f.plan_name ?? "—"}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{formatMemberRm(f.amount_sen)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{f.source}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{f.reason ?? "—"}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-subtle">{f.ledger_entry_id ?? "—"}</DataTableCell>
                        </DataTableRow>
                      );
                    }}
                  </DataTableTBody>
                </DataTableTable>
              </DataTableTableContainer>
            </DataTable>
            {fee_payments.length === 0 && (
              <p className="p-6 text-center text-sm text-ink-muted">No fee payments recorded.</p>
            )}
          </div>
        </div>
      </section>

      {/* Checkout Attempts */}
      <section className="mb-6">
        <h2 className="mb-1 text-base font-semibold text-ink">Self-Serve Checkout Attempts</h2>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Every self-serve subscription this member started — including <span className="font-medium">pending</span>,{" "}
          <span className="font-medium">failed</span> and <span className="font-medium">expired</span> ones. Use this to
          answer &ldquo;I paid but I&apos;m not active&rdquo;.
        </p>
        <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
          <div className="max-w-full overflow-x-auto">
            <DataTable data={checkout_attempts} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-border">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Ref</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Tier</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Fee</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Charged</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Channel</DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-border">
                    {({ item }) => {
                      const a = item as unknown as MembershipDetail["checkout_attempts"][number];
                      return (
                        <DataTableRow key={a.id}>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatMemberDate(a.date)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 font-mono text-theme-xs text-ink-muted">{a.subscription_number}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{a.plan_name ?? "—"}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <Tag severity={attemptSeverity[a.status]}>{a.status}</Tag>
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatMemberRm(a.fee_sen)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatMemberRm(a.total_charged_sen)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{a.channel_code}</DataTableCell>
                        </DataTableRow>
                      );
                    }}
                  </DataTableTBody>
                </DataTableTable>
              </DataTableTableContainer>
            </DataTable>
            {checkout_attempts.length === 0 && (
              <p className="p-6 text-center text-sm text-ink-muted">No self-serve attempts.</p>
            )}
          </div>
        </div>
      </section>

      {/* Renewal Reminders */}
      <section className="mb-6">
        <h2 className="mb-1 text-base font-semibold text-ink">Renewal Reminders</h2>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Emails sent 3 days before and 1 day after each period ends, and one WhatsApp message the day before to a
          member who opted in (Malaysia dates). <span className="font-medium">Skipped</span> means the member renewed
          first, stopped messages, or reminders were switched off.
        </p>
        <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
          <div className="max-w-full overflow-x-auto">
            <DataTable data={reminders} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-border">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Reminder</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Period ends</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Sent</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Error</DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-border">
                    {({ item }) => {
                      const r = item as unknown as MembershipDetail["reminders"][number];
                      return (
                        <DataTableRow key={r.id}>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{reminderKind[r.kind]}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatMemberDate(r.period_ends_at)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <Tag severity={reminderSeverity[r.status]}>{r.status}</Tag>
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{formatMemberDate(r.sent_at)}</DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{r.error ?? "—"}</DataTableCell>
                        </DataTableRow>
                      );
                    }}
                  </DataTableTBody>
                </DataTableTable>
              </DataTableTableContainer>
            </DataTable>
            {reminders.length === 0 && (
              <p className="p-6 text-center text-sm text-ink-muted">No reminders sent yet.</p>
            )}
          </div>
        </div>
      </section>

      {/* Member Orders summary */}
      <section>
        <div className="mb-3 flex items-center justify-between gap-3">
          <h2 className="text-base font-semibold text-ink">Member Orders</h2>
          <Link
            href={`/admin/orders?search=${encodeURIComponent(member.email)}`}
            className="text-theme-sm text-cyan-ink hover:underline"
          >
            View orders →
          </Link>
        </div>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <StatCard label="Member-priced orders">{orders_summary.count}</StatCard>
          <StatCard label="Total spent">{formatMemberRm(orders_summary.total_spent_sen)}</StatCard>
          <StatCard label="Margin given up">{formatMemberRm(orders_summary.margin_forgone_sen)}</StatCard>
        </div>
      </section>
    </div>
  );
}
