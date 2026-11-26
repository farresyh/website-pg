"use client";

import Link from "next/link";
import type { Paginated } from "@/lib/portal";
import { billingStatus, type BillingPayment } from "@/lib/billing";
import { dateAndTime, formatRm } from "@/lib/format";
import { Badge, Pager, Skeleton } from "@/components/composites";

/**
 * Purchase Balance → Billing (ADR-131 2026-11-26 addendum): every payment,
 * newest first. Money is the server's; a row that was not paid shows its
 * amount with fee and total as "—" and is labelled "Not charged". A pending
 * row links to Overview, which alone resumes or cancels it (ADR-135).
 */
export default function BillingTable({
  payments,
  onPage,
  onReceipt,
}: {
  payments: Paginated<BillingPayment> | null;
  onPage: (page: number) => void;
  onReceipt: (receiptNumber: string) => void;
}) {
  if (!payments) {
    return (
      <div className="space-y-2 p-5">
        {Array.from({ length: 4 }, (_, i) => (
          <Skeleton key={i} className="h-12" />
        ))}
      </div>
    );
  }
  if (payments.data.length === 0) return <p className="p-8 text-center text-sm text-ink-subtle">No payments yet. Every Add Balance will be listed here with its receipt.</p>;

  return (
    <>
      <ul className="divide-y divide-border md:hidden">
        {payments.data.map((payment) => {
          const when = dateAndTime(payment.date);
          return (
            <li key={key(payment)} className="flex flex-col gap-2 px-4 py-3">
              <span className="flex items-start justify-between gap-3">
                <StatusCell payment={payment} />
                <span className="flex shrink-0 flex-col items-end">
                  <span className="text-sm font-semibold text-ink">{payment.total_sen !== null ? formatRm(payment.total_sen) : formatRm(payment.amount_sen)}</span>
                  <span className="text-xs text-ink-subtle">
                    {when.date}, {when.time}
                  </span>
                </span>
              </span>
              <span className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-ink-subtle">
                <span>Added {formatRm(payment.amount_sen)}</span>
                {payment.fee_sen !== null && <span>Fee {formatRm(payment.fee_sen)}</span>}
                <span>{payment.method}</span>
              </span>
              <Action payment={payment} onReceipt={onReceipt} placeholder={false} />
            </li>
          );
        })}
      </ul>
      <div className="relative hidden overflow-x-auto md:block">
        <table className="w-full border-collapse text-left">
          <thead>
            <tr className="bg-subtle text-xs font-semibold text-ink-subtle [&>th]:h-10 [&>th]:whitespace-nowrap [&>th]:border-b [&>th]:border-border [&>th]:px-3 [&>th:first-child]:pl-5 [&>th:last-child]:pr-5">
              <th>Date</th>
              <th>Status</th>
              <th className="text-right">Added to balance</th>
              <th className="text-right">Fee</th>
              <th className="text-right">Total paid</th>
              <th>Method</th>
              <th>Receipt</th>
            </tr>
          </thead>
          <tbody>
            {payments.data.map((payment) => {
              const when = dateAndTime(payment.date);
              return (
                <tr key={key(payment)} className="border-b border-border text-[13px] last:border-b-0 hover:bg-subtle [&>td]:h-[60px] [&>td]:px-3 [&>td:first-child]:pl-5 [&>td:last-child]:pr-5">
                  <td className="whitespace-nowrap">
                    <span className="block text-[13px] font-medium text-ink-muted">{when.date}</span>
                    <span className="block text-xs text-ink-subtle">{when.time}</span>
                  </td>
                  <td>
                    <StatusCell payment={payment} />
                  </td>
                  <td className="whitespace-nowrap text-right font-medium text-ink">{formatRm(payment.amount_sen)}</td>
                  <td className="whitespace-nowrap text-right text-ink-muted">{payment.fee_sen !== null ? formatRm(payment.fee_sen) : "—"}</td>
                  <td className="whitespace-nowrap text-right font-semibold text-ink">{payment.total_sen !== null ? formatRm(payment.total_sen) : "—"}</td>
                  <td className="whitespace-nowrap text-ink-muted">{payment.method}</td>
                  <td className="whitespace-nowrap">
                    <Action payment={payment} onReceipt={onReceipt} placeholder />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      <Pager page={payments.current_page} lastPage={payments.last_page} total={payments.total} perPage={payments.per_page} onPage={onPage} />
    </>
  );
}

function key(payment: BillingPayment): string {
  return payment.receipt_number ?? `${payment.kind}-${payment.date}-${payment.amount_sen}`;
}

function StatusCell({ payment }: { payment: BillingPayment }) {
  const status = billingStatus(payment);
  return (
    <span className="flex min-w-0 flex-col items-start gap-0.5">
      <Badge tone={status.tone}>{status.label}</Badge>
      {status.detail && <span className="text-xs text-ink-subtle">{status.detail}</span>}
    </span>
  );
}

/** `placeholder`: a table cell shows "—" when there is nothing to do; a phone card shows nothing. */
function Action({ payment, onReceipt, placeholder }: { payment: BillingPayment; onReceipt: (receiptNumber: string) => void; placeholder: boolean }) {
  if (payment.receipt_number) {
    const number = payment.receipt_number;
    return (
      <button type="button" onClick={() => onReceipt(number)} className="w-fit text-xs font-semibold text-cyan-ink hover:underline">
        Download {number}
      </button>
    );
  }
  if (payment.status === "pending") {
    return (
      <Link href="/balance" className="w-fit text-xs font-semibold text-cyan-ink hover:underline">
        Continue on Overview
      </Link>
    );
  }
  return placeholder ? <span className="text-xs text-ink-subtle">—</span> : null;
}
