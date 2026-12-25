import { apiFetch } from "@/lib/api-client";
import type { DeliveryStatus } from "@/lib/portal";

/** ADR-149: the Reports page, one read. Earnings are null for an owned brand (no markup). */
export type KpiChange = { pct: number | null; direction: "up" | "down" | "flat" | "new" } | null;

export interface ReportSummary {
  sales: number;
  orders: number;
  avg_order_value: number;
  earnings: number | null;
  customers: number;
  repeat_customer_pct: number;
  compare: {
    previous_range: { from: string; to: string; until: string | null };
    changes: Record<"sales" | "orders" | "avg_order_value" | "earnings" | "customers", KpiChange>;
  } | null;
}

export type CustomerSegmentKey = "vip" | "frequent" | "dormant" | "new" | "one_time" | "none";

export interface ReportResponse {
  summary: ReportSummary;
  trend: { date: string; sales: number; orders: number }[];
  busy_hours: { hour: number; orders: number }[];
  highlights: {
    best_day: { date: string; sales: number; orders: number } | null;
    biggest_order: { order_number: string; amount: number; game_name: string | null; package_name: string | null } | null;
  };
  games: { game_name: string; image_url: string | null; sales: number; orders: number; earnings: number | null; pct_of_sales: number }[];
  products: { game_name: string; product_name: string; sales: number; orders: number; earnings: number | null }[];
  /** One row per category; the name comes from the backend (ADR-022 2026-12-11 PayLater addendum, decision 10). */
  payment_methods: { payment_method: string; payment_method_label: string; sales: number; orders: number; pct_of_sales: number }[];
  customers: {
    segments: Record<CustomerSegmentKey, number>;
    new_customers: number;
    returning_customers: number;
    top: { customer_email: string; customer_name: string | null; segment: CustomerSegmentKey | null; orders_count: number; total_spent: number; last_order_at: string }[];
  };
  outcome: { total: number; by_status: Record<DeliveryStatus, number>; success_rate_pct: number };
}

export function getReport(token: string, range: { from?: string; to?: string }, compare: "previous" | "month_to_date" | null) {
  const query = new URLSearchParams();
  if (range.from) query.set("from", range.from);
  if (range.to) query.set("to", range.to);
  if (compare) query.set("compare", compare);
  return apiFetch<ReportResponse>(`/api/affiliate/reports?${query.toString()}`, { token });
}
