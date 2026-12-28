import { apiFetch, downloadFile } from "@/lib/api-client";
import type { LedgerEntry, Paginated } from "@/lib/portal";
import type { RebateClaimResult, RebatePage } from "@/lib/rebate";
import type { BillingPayment } from "@/lib/billing";

/**
 * ADR-072 decision 5 / PR-G: the Reseller portal's own
 * five-screen backend calls — Purchase Balance (balance + add balance +
 * ledger history; the API path stays `/wallet`, ADR-131 decision 2), Profile (view-only), API Keys (full self-service). Mirrors
 * `lib/portal.ts`'s role for the Affiliate side; kept in its own file
 * since the two account types' screens don't overlap beyond Orders
 * (which stays in `portal.ts`, parameterized by ownerType).
 */

/** ADR-131 decisions 4-7: the server's limits, so the portal keeps no second constant. */
export interface BalanceLimits {
  min_topup_sen: number;
  max_topup_sen: number;
  balance_cap_sen: number;
  /** The most that can be added right now: max(0, cap − balance). */
  headroom_sen: number;
}

/** ADR-135 decision 1: the one unpaid top-up, read from the database (no link: resume gives it). */
export interface PendingTopup {
  reference: string;
  amount_sen: number;
  total_charged_sen: number;
  channel_code: string;
  expires_at: string;
  /** False while CHIP's purchase is still being set up (no Pay or Cancel then). */
  has_link: boolean;
}

export interface WalletResponse {
  balance: number;
  entries: Paginated<LedgerEntry & { receipt_name: string | null; receipt_number?: string | null }>;
  limits: BalanceLimits;
  pending_topup: PendingTopup | null;
}

export function getWallet(token: string, page = 1) {
  return apiFetch<WalletResponse>(`/api/reseller-portal/wallet?page=${page}`, { token });
}

/** ADR-131 2026-11-26 addendum: the Billing tab, every payment newest first, 20 to a page. */
export function getBilling(token: string, page = 1) {
  return apiFetch<Paginated<BillingPayment>>(`/api/reseller-portal/wallet/billing?page=${page}`, { token });
}

/** Fetches the Payment Receipt PDF (ADR-131 decision 9) and hands it to the browser as a download. */
export function downloadReceipt(token: string, receiptNumber: string): Promise<void> {
  return downloadFile(`/api/reseller-portal/wallet/receipts/${encodeURIComponent(receiptNumber)}`, `${receiptNumber}.pdf`, token);
}

export interface TopupResponse {
  reference: string;
  checkout_url: string | null;
  amount_sen: number;
  total_charged_sen: number;
  expires_at: string;
}

export function topupWallet(token: string, amountSen: number, channelCode: string, fpxBankCode: string | null = null) {
  return apiFetch<TopupResponse>("/api/reseller-portal/wallet/topup", {
    method: "POST",
    token,
    // ADR-130: the bank picked on our page; FPX only, the backend refuses it elsewhere.
    body: { amount_sen: amountSen, channel_code: channelCode, fpx_bank_code: fpxBankCode ?? undefined },
  });
}

/** ADR-135 decision 2: the stored link, verified with CHIP first; a 409 means it can no longer be paid. */
export function resumeTopup(token: string, reference: string) {
  return apiFetch<{ checkout_url: string }>(`/api/reseller-portal/wallet/topup/${encodeURIComponent(reference)}/resume`, { method: "POST", token });
}

/** ADR-135 decision 5: decided by CHIP; any outcome but `cancelled` comes back as a 409 with its message. */
export function cancelTopup(token: string, reference: string) {
  return apiFetch<{ outcome: "cancelled"; message: string }>(`/api/reseller-portal/wallet/topup/${encodeURIComponent(reference)}/cancel`, { method: "POST", token });
}

export interface ResellerProfile {
  business_name: string;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
  tier_name: string | null;
  is_active: boolean;
}

export function getResellerProfile(token: string) {
  return apiFetch<ResellerProfile>("/api/reseller-portal/profile", { token });
}

export interface ResellerApiKeyRow {
  id: number;
  name: string;
  allowed_ips: string[];
  last_used_at: string | null;
  last_used_ip: string | null;
  revoked_at: string | null;
  created_at: string | null;
}

/**
 * ADR-161 decision 7: live and test keys, and their webhooks, are the same
 * screens on the same controllers. The path says which side; each side
 * answers 404 for the other's key.
 */
export type IntegrationMode = "live" | "test";

const INTEGRATION_BASE: Record<IntegrationMode, string> = {
  live: "/api/reseller-portal",
  test: "/api/reseller-portal/test-mode",
};

export function listApiKeys(token: string, mode: IntegrationMode) {
  return apiFetch<ResellerApiKeyRow[]>(`${INTEGRATION_BASE[mode]}/api-keys`, { token });
}

export function issueApiKey(token: string, mode: IntegrationMode, name: string) {
  return apiFetch<ResellerApiKeyRow & { plain_text_key: string }>(`${INTEGRATION_BASE[mode]}/api-keys`, {
    method: "POST",
    token,
    body: { name },
  });
}

/** ADR-084 PR-4: replace one key's IP allowlist. An empty array = any IP (opt-in). */
export function updateApiKeyAllowedIps(token: string, mode: IntegrationMode, id: number, allowedIps: string[]) {
  return apiFetch<ResellerApiKeyRow>(`${INTEGRATION_BASE[mode]}/api-keys/${id}`, {
    method: "PATCH",
    token,
    body: { allowed_ips: allowedIps },
  });
}

export function revokeApiKey(token: string, mode: IntegrationMode, id: number) {
  return apiFetch<void>(`${INTEGRATION_BASE[mode]}/api-keys/${id}`, { method: "DELETE", token });
}

/**
 * ADR-084 PR-3 decision 4/10: the single delivery-webhook endpoint —
 * URL + secret (shown once, rotatable), active toggle, and the
 * dead-letter delivery log.
 */
export interface ResellerWebhook {
  url: string;
  is_active: boolean;
  created_at: string | null;
  updated_at: string | null;
}

export interface ResellerWebhookDelivery {
  id: number;
  event: string;
  event_id: string;
  order_number: string | null;
  status: "pending" | "delivered" | "failed" | "exhausted";
  attempts: number;
  last_response_code: number | null;
  next_retry_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export function getWebhook(token: string, mode: IntegrationMode) {
  return apiFetch<{ webhook: ResellerWebhook | null }>(`${INTEGRATION_BASE[mode]}/webhook`, { token });
}

/** `secret` is non-null ONLY when it was just generated (first time you set a URL). */
export function setWebhook(token: string, mode: IntegrationMode, url: string) {
  return apiFetch<{ webhook: ResellerWebhook; secret: string | null }>(`${INTEGRATION_BASE[mode]}/webhook`, {
    method: "POST",
    token,
    body: { url },
  });
}

export function rotateWebhookSecret(token: string, mode: IntegrationMode) {
  return apiFetch<{ secret: string }>(`${INTEGRATION_BASE[mode]}/webhook/rotate-secret`, { method: "POST", token });
}

export function setWebhookActive(token: string, mode: IntegrationMode, isActive: boolean) {
  return apiFetch<{ webhook: ResellerWebhook }>(`${INTEGRATION_BASE[mode]}/webhook/status`, {
    method: "PATCH",
    token,
    body: { is_active: isActive },
  });
}

export function deleteWebhook(token: string, mode: IntegrationMode) {
  return apiFetch<void>(`${INTEGRATION_BASE[mode]}/webhook`, { method: "DELETE", token });
}

export function listWebhookDeliveries(token: string, mode: IntegrationMode, page = 1) {
  return apiFetch<Paginated<ResellerWebhookDelivery>>(`${INTEGRATION_BASE[mode]}/webhook/deliveries?page=${page}`, { token });
}

export interface PaymentChannel {
  channel_code: string;
  label: string;
  category: string;
}

/** Public, no-auth — the catalog's reseller top-up list (ADR-022 2026-12-04 addendum, decision 14), the one the bot reads. */
export function listPaymentChannels() {
  return apiFetch<PaymentChannel[]>("/api/catalog/payment-methods?surface=reseller_topup");
}

/** ADR-139 decision 41: the Rebate page and the dashboard card, own tier only. */
export function getRebate(token: string) {
  return apiFetch<RebatePage>("/api/reseller-portal/rebate", { token });
}

/**
 * ADR-139 decisions 11, 16: the claim carries only the month and the step
 * (0 = the month's adjustment) plus the terms tick; the server computes the
 * amount. A 422 is keyed `terms` (accept first) or `rebate` (refused).
 */
export function claimRebate(token: string, claim: { year: number; month: number; step: number; accept_terms?: boolean }) {
  return apiFetch<RebateClaimResult>("/api/reseller-portal/rebate/claim", { method: "POST", token, body: claim });
}
