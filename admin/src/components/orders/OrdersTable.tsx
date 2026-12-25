"use client";

/** The Orders list's table and its paging. Split out of `app/admin/orders/page.tsx` (ADR-157). */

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
import { type OrderListItem, listOrders } from "@/lib/orders";
import { formatRm } from "@/lib/money";
import { paidThroughLabel } from "@/lib/payment-methods";
import { StatusText, deliveryStatusSeverity, paymentStatusSeverity } from "@/components/orders/StatusText";
import type { ToggleableColumnKey } from "@/components/orders/OrderFilters";

/**
 * ADR-108 decision 2 — at most one compensation Tag per row now,
 * replacing the old up-to-4-pill stack (a real order on prod showed
 * Voucher Paid + Voucher Issued + Restored simultaneously). Priority,
 * most-final-state wins: Restored > Wallet Refunded > Voucher Issued >
 * Voucher Paid (the least informative — just the payment method, not a
 * compensation outcome). Order Detail's own RefundInformationCards
 * still shows every independent fact in full; this only declutters the
 * list row.
 */
function primaryCompensationTag(
  order: Pick<OrderListItem, "has_voucher_restored" | "has_wallet_refund" | "has_compensation_voucher" | "has_used_voucher">,
): { label: string; severity: "secondary" | "warn" | "success" | "info" } | null {
  if (order.has_voucher_restored) return { label: "Restored", severity: "success" };
  if (order.has_wallet_refund) return { label: "Wallet Refunded", severity: "info" };
  if (order.has_compensation_voucher) return { label: "Voucher Issued", severity: "warn" };
  if (order.has_used_voucher) return { label: "Voucher Paid", severity: "secondary" };
  return null;
}

interface Props {
  page: Awaited<ReturnType<typeof listOrders>> | null;
  loading: boolean;
  hiddenColumns: Set<ToggleableColumnKey>;
  onOpen: (id: number) => void;
  setPageNumber: (update: (page: number) => number) => void;
}

export default function OrdersTable({ page, loading, hiddenColumns, onOpen, setPageNumber }: Props) {
  return (
    <>
      <div className="overflow-hidden rounded-lg border border-border bg-surface">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={page?.data ?? []} dataKey="id" loading={loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Order #</DataTableTHeadCell>
                    {!hiddenColumns.has("customer") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Customer</DataTableTHeadCell>}
                    {!hiddenColumns.has("game") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Game / Package</DataTableTHeadCell>}
                    {!hiddenColumns.has("source") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Source</DataTableTHeadCell>}
                    {!hiddenColumns.has("amount") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Final Amount</DataTableTHeadCell>}
                    {!hiddenColumns.has("payment") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Payment</DataTableTHeadCell>}
                    {!hiddenColumns.has("delivery") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Delivery</DataTableTHeadCell>}
                    {!hiddenColumns.has("date") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>}
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const order = item as unknown as OrderListItem;

                    return (
                      <DataTableRow key={order.id}>
                        <DataTableCell className="px-5 py-4 font-mono text-code-id font-medium text-ink">{order.order_number}</DataTableCell>
                        {!hiddenColumns.has("customer") && <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{order.customer_email}</DataTableCell>}
                        {!hiddenColumns.has("game") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                            {order.game?.name ?? "—"}
                            {order.package?.name && <span className="text-theme-xs text-ink-subtle"> · {order.package.name}</span>}
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("source") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                            {/* A wallet order's own affiliate is always the platform's primary brand (ADR-073 decision 5) — wallet_reseller is the one that actually answers "where from". ADR-108 decision 5 — "Direct" for the primary brand's own order, a real name only for a genuine partner Affiliate (both carry a non-null affiliate, only is_primary tells them apart). */}
                            {order.wallet_reseller ? (
                              <span>
                                Reseller: <span className="font-medium text-ink">{order.wallet_reseller.business_name}</span>
                              </span>
                            ) : order.affiliate && !order.affiliate.is_primary ? (
                              order.affiliate.business_name
                            ) : (
                              "Direct"
                            )}
                          </DataTableCell>
                        )}
                        {/* ADR-104: two-line cell (main value + a quiet sub-line) —
                            same fields already on OrderListItem, no data/label
                            change, just how the existing payment_method reads
                            here. */}
                        {!hiddenColumns.has("amount") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <span className="font-medium text-ink">{formatRm(order.final_amount)}</span>
                            {order.payment_method && (
                              <div className="text-theme-xs text-ink-muted">{paidThroughLabel(order.payment_method, order.payment_channel_label)}</div>
                            )}
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("payment") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <StatusText severity={paymentStatusSeverity[order.payment_status]}>{order.payment_status}</StatusText>
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("delivery") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <div className="flex flex-wrap items-center gap-1.5">
                              <StatusText severity={deliveryStatusSeverity[order.delivery_status]}>{order.delivery_status}</StatusText>
                              {/* ADR-108 decision 2 — at most one compensation Tag, priority-picked (see primaryCompensationTag()); was up to 4 stacked pills (ADR-102 decision 12 / ADR-024 addendum), decluttered here. Order Detail's RefundInformationCards still shows every fact in full. */}
                              {(() => {
                                const tag = primaryCompensationTag(order);
                                return tag && <Tag severity={tag.severity}>{tag.label}</Tag>;
                              })()}
                            </div>
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("date") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                            {new Date(order.created_at).toLocaleString()}
                          </DataTableCell>
                        )}
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          {/* ADR-104: label stays "View" — same button, same
                              action, same destination — only its emphasis
                              (filled vs outlined) follows the delivery
                              status, matching the artifact's own Failed-row
                              treatment. No new button, no relabel. */}
                          <Button
                            size="small"
                            variant={order.delivery_status === "failed" || order.delivery_status === "partially_delivered" ? undefined : "outlined"}
                            onClick={() => onOpen(order.id)}
                          >
                            View
                          </Button>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {page?.data.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No orders found.</p>
          )}
        </div>
      </div>

      {page && page.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-sm text-ink-muted">
          <span>Page {page.current_page} of {page.last_page} ({page.total} total)</span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page.current_page <= 1} onClick={() => setPageNumber((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={page.current_page >= page.last_page} onClick={() => setPageNumber((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}
    </>
  );
}
