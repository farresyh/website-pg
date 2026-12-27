import { apiFetch } from "@/lib/api-client";
import type { RejectedPackage } from "@/lib/campaigns";

/** ADR-158: the Event promos tab's API. Every figure is integer sen, computed server-side (EventPromoReport). */

export type EventPromoStatus = "scheduled" | "live" | "used_up" | "ended";

export interface EventPromo {
  id: number;
  name: string;
  brand: { id: number; name: string };
  /** Frozen when it was made: the affiliate's balance pays, or we do. */
  paid_by_affiliate: boolean;
  code: string;
  discount_percent: number;
  max_discount_sen: number | null;
  min_order_sen: number | null;
  budget_sen: number;
  starts_at: string;
  ends_at: string;
  ended_at: string | null;
  status: EventPromoStatus;
  /** Taken from the budget, orders not delivered yet included; `pending_sen` is that part. */
  used_sen: number;
  pending_sen: number;
  /** Kept back from the affiliate's payout. */
  held_sen: number;
  orders: number;
  sales_sen: number;
  platform_profit_sen: number;
  affiliate_profit_sen: number;
}

export interface EventPromoRedemption {
  id: number;
  order_id: number;
  order_number: string;
  created_at: string | null;
  selling_price_sen: number;
  kept_sen: number;
  payment_status: string;
  delivery_status: string;
}

export interface EventPromoDetail extends EventPromo {
  agreement_note: string | null;
  has_redemptions: boolean;
  /** Null when the brand has no live shop domain. */
  share_url: string | null;
  redemptions_shown: number;
  redemptions: EventPromoRedemption[];
}

export interface PromoBrand {
  id: number;
  name: string;
  paid_by_affiliate: boolean;
}

export interface EventPromoValues {
  affiliate_id?: number;
  code?: string;
  agreement_note?: string | null;
  name: string;
  discount_percent?: number;
  max_discount_sen: number | null;
  min_order_sen: number | null;
  budget_sen: number;
  starts_at: string | null;
  ends_at: string | null;
}

export interface EventPromoCheck {
  paid_by_affiliate: boolean;
  available_sen: number | null;
  packages: number;
  below_minimum: number;
  refused: RejectedPackage[];
  losing: (RejectedPackage & { affiliate_profit_sen: number })[];
  lowest_profit_sen: number | null;
  highest_profit_sen: number | null;
}

export const listEventPromos = () => apiFetch<{ promos: EventPromo[]; brands: PromoBrand[] }>("/api/event-promos");

export const getEventPromo = (id: number) => apiFetch<EventPromoDetail>(`/api/event-promos/${id}`);

export const createEventPromo = (body: EventPromoValues) => apiFetch<{ id: number }>("/api/event-promos", { method: "POST", body });

export const updateEventPromo = (id: number, body: EventPromoValues) => apiFetch<{ id: number }>(`/api/event-promos/${id}`, { method: "PATCH", body });

export const endEventPromo = (id: number) => apiFetch<{ id: number }>(`/api/event-promos/${id}/end`, { method: "POST" });

export function checkEventPromo(q: { affiliate_id: number; discount_percent: number; max_discount_sen: number | null; min_order_sen: number | null }) {
  const params = new URLSearchParams();
  Object.entries(q).forEach(([key, value]) => {
    if (value !== null) params.set(key, String(value));
  });
  return apiFetch<EventPromoCheck>(`/api/event-promos/check?${params}`);
}

export const STATUS_TAG: Record<EventPromoStatus, { label: string; severity: "success" | "info" | "warn" | "secondary" }> = {
  live: { label: "Live", severity: "success" },
  scheduled: { label: "Scheduled", severity: "info" },
  used_up: { label: "Budget used up", severity: "warn" },
  ended: { label: "Ended", severity: "secondary" },
};

const day = (iso: string) => new Date(iso).toLocaleString("en-MY", { timeZone: "Asia/Kuala_Lumpur", day: "numeric", month: "short", year: "numeric", hour: "numeric", minute: "2-digit" });

/** "10 Dec 2026, 12:00 pm – 26 Dec 2026, 11:59 pm", Malaysia time; an early end is the real one. */
export const windowLabel = (p: EventPromo) => `${day(p.starts_at)} – ${day(p.ended_at !== null && p.ended_at < p.ends_at ? p.ended_at : p.ends_at)}`;
