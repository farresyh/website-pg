import { apiFetch } from "@/lib/api-client";
import type { MarkOrderDeliveredValues, OrderDetail, OrderListItem, OrderPage, ResendOption } from "@/lib/orders";

/**
 * Middleware › Sandbox (ADR-018, ADR-160): test orders on the services a real
 * order uses, with a simulated supplier and play money. Every endpoint
 * refuses a real order.
 */
export type SandboxScenario =
  | "delivered"
  | "failed"
  | "pending_delivered"
  | "pending_failed"
  | "needs_review"
  | "failed_refunded"
  | "pending_failed_refunded"
  | "combo_partial"
  | "cutoff";

interface ScenarioInfo {
  value: SandboxScenario;
  label: string;
  /** What the person will see happen. */
  hint: string;
  /** Left out of the choice when the order is not that kind; the API refuses it too. */
  needs?: "combo" | "single" | "reseller";
}

export const SANDBOX_SCENARIOS: ScenarioInfo[] = [
  { value: "delivered", label: "Delivered", hint: "The supplier delivers at once." },
  { value: "failed", label: "Failed", hint: "The supplier refuses the order. Nothing is refunded by itself, so you can send it again." },
  { value: "pending_delivered", label: "Waits, then delivered", hint: "The supplier accepts, answers after a minute or two, and delivers." },
  { value: "pending_failed", label: "Waits, then failed", hint: "The supplier accepts, then says after a minute or two that it failed." },
  { value: "needs_review", label: "Needs review", hint: "The supplier's answer is unclear, so a person has to decide." },
  { value: "failed_refunded", label: "Failed, then refunded", hint: "The order fails, and the test balance gets its money back after a minute or two.", needs: "reseller" },
  { value: "pending_failed_refunded", label: "Waits, then failed and refunded", hint: "The supplier accepts, then fails after a minute or two. The test balance gets its money back after that.", needs: "reseller" },
  { value: "combo_partial", label: "Partly delivered", hint: "The first part of the combo arrives and the rest fails.", needs: "combo" },
  { value: "cutoff", label: "Held by a supplier cutoff", hint: "The supplier is closed for its daily cutoff. The order waits two minutes, then delivers.", needs: "single" },
];

export function scenariosFor({ isCombo, isReseller }: { isCombo: boolean; isReseller: boolean }): ScenarioInfo[] {
  return SANDBOX_SCENARIOS.filter(
    ({ needs }) => needs === undefined || (needs === "reseller" ? isReseller : needs === "combo" ? isCombo : !isCombo),
  );
}

export function scenarioLabel(value: SandboxScenario | null | undefined): string {
  return SANDBOX_SCENARIOS.find((s) => s.value === value)?.label ?? "Not set";
}

/** `placed_via` is `reseller_api` for an order placed with a partner's own test key (ADR-161). */
export type SandboxListItem = OrderListItem & { sandbox: { scenario: SandboxScenario } | null; placed_via: string };

export interface SandboxOrderDetail extends OrderDetail {
  sandbox: {
    /** null: an order of the old sandbox screen, until it is sent again. */
    scenario: SandboxScenario | null;
    /** What happens next by itself, or at once with Continue now; null when nothing is left. */
    next_step: "send" | "answer" | "refund" | null;
  };
}

export interface SandboxBalance {
  id: number;
  business_name: string;
  tier_name: string | null;
  is_active: boolean;
  test_balance_sen: number;
}

const URL = "/api/middleware/sandbox";
const post = (path: string, body: object = {}) => apiFetch<SandboxOrderDetail>(`${URL}${path}`, { method: "POST", body });

export function listSandboxOrders(params: { search?: string; page?: number } = {}) {
  const query = new URLSearchParams();
  if (params.search) query.set("search", params.search);
  if (params.page) query.set("page", String(params.page));
  const qs = query.toString();

  return apiFetch<Omit<OrderPage, "data"> & { data: SandboxListItem[] }>(`${URL}${qs ? `?${qs}` : ""}`);
}

export const getSandboxOrder = (id: number) => apiFetch<SandboxOrderDetail>(`${URL}/${id}`);

export interface CreateSandboxOrderValues {
  package_id: number;
  scenario: SandboxScenario;
  /** Left out = a storefront order. */
  reseller_id?: number;
  player_id?: string;
  server_id?: string;
}

export const createSandboxOrder = (values: CreateSandboxOrderValues) => post("", values);

/** Plays the next step now, not at the sweep that runs each minute. */
export const advanceSandboxOrder = (id: number) => post(`/${id}/advance`);

export const replaySandboxOrder = (id: number, values: { scenario: SandboxScenario; package_id?: number; override_reason?: string }) =>
  post(`/${id}/replay`, values);

export const refundSandboxOrder = (id: number) => post(`/${id}/refund`);

export const markSandboxOrderDelivered = (id: number, values: MarkOrderDeliveredValues) => post(`/${id}/mark-delivered`, values);

export const confirmSandboxOrderDeliveryFailed = (id: number, values: { note: string }) => post(`/${id}/confirm-failed`, values);

export function getSandboxResendOptions(id: number) {
  return apiFetch<{ data: ResendOption[] }>(`${URL}/${id}/resend-options`).then((r) => r.data);
}

export const deleteSandboxOrder = (id: number) => apiFetch<{ message: string }>(`${URL}/${id}`, { method: "DELETE" });

export const deleteAllSandboxOrders = () => apiFetch<{ message: string }>(URL, { method: "DELETE" });

export const listSandboxBalances = () => apiFetch<{ data: SandboxBalance[] }>(`${URL}/balances`).then((r) => r.data);

export const setSandboxBalance = (resellerId: number, balanceSen: number) =>
  apiFetch<{ test_balance_sen: number }>(`${URL}/balances/${resellerId}`, { method: "PUT", body: { balance_sen: balanceSen } });
