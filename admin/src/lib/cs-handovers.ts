import { apiFetch } from "@/lib/api-client";
import type { WhatsAppGroup } from "@/lib/whatsapp-groups";

/**
 * ADR-136 2026-12-26 addendum, decisions 8 and 9: chats the support assistant
 * handed to staff, and the CS Staff WhatsApp group told about them. Mirrors
 * `Admin\CsHandoverController`.
 */
export type HandoverStatus = "open" | "with_staff" | "closed";

export interface Handover {
  id: number;
  reason: string;
  order_number: string | null;
  customer_name: string | null;
  phone_last4: string | null;
  summary: string;
  opened_at: string;
  reminded_at: string | null;
  closed_at: string | null;
  closed_by: "staff" | "not_attended" | "returned" | null;
  /** When staff last gave the chat back to the assistant. */
  returned_at: string | null;
  brand: string | null;
}

const REASONS: Record<string, string> = {
  order_failed: "Order failed",
  late: "Order late",
  not_received: "Delivered but not received",
  order_not_found: "Order number matches no order",
  payment_claimed: "Says they paid, order unpaid",
  no_knowledge: "No approved answer",
  wants_human: "Asked for a person",
  guard: "Answer blocked by the text check",
  model_error: "The AI could not answer",
  foreign: "Customer outside Malaysia",
  unreadable: "Sent a picture or voice note",
  reply_cap: "Too many answers in an hour",
  category_off: "Topic switched off",
  not_sent: "The answer never went out",
  other: "Needs help",
};
export const reasonLabel = (reason: string) => REASONS[reason] ?? REASONS.other;

const BASE = "/api/cs-knowledge";

export const listHandovers = (status: HandoverStatus, page: number) =>
  apiFetch<{ data: Handover[]; meta: { current_page: number; last_page: number; total: number } }>(`${BASE}/handovers?status=${status}&page=${page}`);
export const giveBack = (id: number) => apiFetch<{ returned: boolean }>(`${BASE}/handovers/${id}/give-back`, { method: "POST" });
export const listStaffGroups = () => apiFetch<WhatsAppGroup[]>(`${BASE}/staff-groups`);
export const linkStaffGroup = (whatsappGroupId: string) =>
  apiFetch<WhatsAppGroup>(`${BASE}/staff-groups`, { method: "POST", body: { whatsapp_group_id: whatsappGroupId } });
export const setStaffGroupActive = (id: number, isActive: boolean) =>
  apiFetch<WhatsAppGroup>(`${BASE}/staff-groups/${id}/status`, { method: "PATCH", body: { is_active: isActive } });
