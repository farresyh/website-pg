import { apiFetch, apiUpload } from "@/lib/api-client";

/** ADR-028 + its 2026-08-22 addendum — the Settings screen's three tabs. */

export interface Branding {
  id: number;
  affiliate_id: number;
  store_name: string;
  description: string | null;
  // ADR-089: primary brand's logo/favicon — same upload pipeline as the
  // affiliate portal's Branding tab, just admin-gated.
  logo_url: string | null;
  favicon_url: string | null;
  support_email: string | null;
  support_phone: string | null;
  telegram_contact_link: string | null;
  social_links: { facebook?: string; instagram?: string; tiktok?: string; youtube?: string; whatsapp?: string } | null;
}

export interface FooterSettings {
  id: number;
  affiliate_id: number;
  footer_text: string | null;
  terms_content: string | null;
  privacy_content: string | null;
  about_us_content: string | null;
  refund_policy_content: string | null;
  footer_game_ids: number[] | null;
}

export interface PlatformSettings {
  id: number;
  currency: string;
  vip_spend_threshold_sen: number;
  maintenance_mode: boolean;
  maintenance_message: string | null;
  membership_enabled: boolean;
  membership_reward_game_id: number | null;
  whatsapp_notifications_enabled: boolean;
  // ADR-116 2026-12-06 addendum, decision 16 — the order payment receipt email.
  payment_receipt_email_enabled: boolean;
  email_plunk_enabled: boolean;
  // ADR-039 2026-12-20 addendum — where every ops alert goes; null = every active admin.
  ops_alert_emails: string[] | null;
  // ADR-055 2026-12-08 addendum (item 150) — Membership and Night Market shown to buyers.
  buyer_promo_enabled: boolean;
  buyer_promo_whatsapp_enabled: boolean;
  buyer_promo_min_saving_sen: number;
  // ADR-116 second 2026-11-26 addendum, decision 6.
  opt_in_checkout_on_order_message: boolean;
  membership_whatsapp_reminders_enabled: boolean;
  // ADR-124 decision 10 — Customer Login Policy.
  credential_close_grace_hours: number;
  credential_unpaid_hours: number;
  credential_max_days: number;
  credential_reveal_limit_per_hour: number;
  credential_consent_text: string | null;
  // ADR-131 decision 4 — Purchase Balance limits (sen).
  topup_max_sen: number;
  balance_cap_default_sen: number;
  // ADR-076 2026-11-12 addendum — `.topupbaki`'s method; null = the first offered.
  bot_topup_payment_method_id: number | null;
  // ADR-075 2026-11-14 addendum — a bot money command older than this (minutes) is not run.
  bot_command_max_age_minutes: number;
  // ADR-131 decision 11 — seller details printed on top-up receipts.
  company_legal_name: string | null;
  company_reg_no: string | null;
  company_address: string | null;
  // ADR-142 decision 25 — reseller dormancy (off by default).
  reseller_dormancy_enabled: boolean;
  reseller_dormancy_enabled_at: string | null;
  reseller_dormancy_days: number;
  reseller_dormancy_warning_days: number;
  // ADR-159 decision 17: ordering in the reseller portal, for everyone (closed by default).
  portal_ordering_open: boolean;
  // ADR-140 2026-11-22 addendum (2) — stated on every brand's storefront.
  delivery_estimate: string;
  support_hours: string | null;
  // ADR-141 decision 34 (2026-11-27 addendum) — the home page's recent-purchases ticker.
  recent_purchases_ticker_enabled: boolean;
  // ADR-141 decisions 13 and 18 — Night Market: cut as permille of markup, floor as basis points of cost.
  night_market_enabled: boolean;
  night_market_min_cut_permille: number;
  night_market_max_cut_permille: number;
  night_market_combo_max_cut_permille: number;
  night_market_min_profit_bps: number;
  night_market_min_saving_sen: number;
  night_market_alert_saving_sen: number;
}

export interface PaymentMethodChoice {
  id: number;
  label: string;
  channel_code: string;
  is_active: boolean;
  /** ADR-022 2026-12-04 addendum, decision 14: offered on reseller top-ups. */
  offered_reseller_topup: boolean;
}

export interface SettingsIndexResponse {
  branding: Branding;
  footer: FooterSettings;
  platform: PlatformSettings;
  payment_methods: PaymentMethodChoice[];
}

export type UpdateBrandingValues = Pick<
  Branding,
  "store_name" | "description" | "support_email" | "support_phone" | "telegram_contact_link" | "social_links"
>;

export type UpdateFooterValues = Pick<
  FooterSettings,
  "footer_text" | "terms_content" | "privacy_content" | "about_us_content" | "refund_policy_content" | "footer_game_ids"
>;

export type UpdatePlatformValues = Pick<
  PlatformSettings,
  | "maintenance_mode"
  | "maintenance_message"
  | "vip_spend_threshold_sen"
  | "whatsapp_notifications_enabled"
> &
  Partial<Pick<PlatformSettings, "company_legal_name" | "company_reg_no" | "company_address" | "delivery_estimate" | "support_hours" | "opt_in_checkout_on_order_message" | "membership_whatsapp_reminders_enabled" | "recent_purchases_ticker_enabled" | "payment_receipt_email_enabled" | "email_plunk_enabled" | "buyer_promo_enabled" | "buyer_promo_whatsapp_enabled" | "buyer_promo_min_saving_sen">>;

export type UpdatePurchaseBalancePolicyValues = Pick<
  PlatformSettings,
  "topup_max_sen" | "balance_cap_default_sen" | "bot_topup_payment_method_id" | "bot_command_max_age_minutes"
>;

export type UpdateResellerDormancyPolicyValues = Pick<
  PlatformSettings,
  "reseller_dormancy_enabled" | "reseller_dormancy_days" | "reseller_dormancy_warning_days"
>;

export type UpdateNightMarketPolicyValues = Pick<
  PlatformSettings,
  | "night_market_enabled"
  | "night_market_min_cut_permille"
  | "night_market_max_cut_permille"
  | "night_market_combo_max_cut_permille"
  | "night_market_min_profit_bps"
  | "night_market_min_saving_sen"
  | "night_market_alert_saving_sen"
>;

export type UpdateCustomerLoginPolicyValues = Pick<
  PlatformSettings,
  | "credential_close_grace_hours"
  | "credential_unpaid_hours"
  | "credential_max_days"
  | "credential_reveal_limit_per_hour"
> & { credential_consent_text: string };

export function getSettings() {
  return apiFetch<SettingsIndexResponse>("/api/settings");
}

export function updateBranding(values: UpdateBrandingValues) {
  return apiFetch<Branding>("/api/settings/branding", { method: "PUT", body: values });
}

export function uploadBrandingLogo(file: File) {
  const form = new FormData();
  form.append("image", file);
  return apiUpload<Branding>("/api/settings/branding/logo", form);
}

export function deleteBrandingLogo() {
  return apiFetch<Branding>("/api/settings/branding/logo", { method: "DELETE" });
}

export function uploadBrandingFavicon(file: File) {
  const form = new FormData();
  form.append("image", file);
  return apiUpload<Branding>("/api/settings/branding/favicon", form);
}

export function deleteBrandingFavicon() {
  return apiFetch<Branding>("/api/settings/branding/favicon", { method: "DELETE" });
}

export function updateFooterSettings(values: UpdateFooterValues) {
  return apiFetch<FooterSettings>("/api/settings/footer", { method: "PUT", body: values });
}

export function updatePlatformSettings(values: UpdatePlatformValues) {
  return apiFetch<PlatformSettings>("/api/settings/platform", { method: "PUT", body: values });
}

/** ADR-039 2026-12-20 addendum — behind MFA step-up; api-client shows the prompt. An empty list = every active admin. */
export function updateOpsAlertEmails(emails: string[]) {
  return apiFetch<PlatformSettings>("/api/settings/alert-emails", { method: "PUT", body: { ops_alert_emails: emails } });
}

/** ADR-124 decision 10 — behind MFA step-up; api-client shows the prompt. */
export function updateCustomerLoginPolicy(values: UpdateCustomerLoginPolicyValues) {
  return apiFetch<PlatformSettings>("/api/settings/customer-login-policy", { method: "PUT", body: values });
}

/** ADR-142 decision 25 — behind MFA step-up; api-client shows the prompt. */
export function updatePortalOrdering(open: boolean) {
  return apiFetch<PlatformSettings>("/api/settings/portal-ordering", { method: "PUT", body: { portal_ordering_open: open } });
}

export function updateResellerDormancyPolicy(values: UpdateResellerDormancyPolicyValues) {
  return apiFetch<PlatformSettings>("/api/settings/reseller-dormancy-policy", { method: "PUT", body: values });
}

/** ADR-141 decisions 13 and 18 — behind MFA step-up; api-client shows the prompt. */
export function updateNightMarketPolicy(values: UpdateNightMarketPolicyValues) {
  return apiFetch<PlatformSettings>("/api/settings/night-market-policy", { method: "PUT", body: values });
}

/** ADR-131 decision 4 — behind MFA step-up; api-client shows the prompt. */
export function updatePurchaseBalancePolicy(values: UpdatePurchaseBalancePolicyValues) {
  return apiFetch<PlatformSettings>("/api/settings/purchase-balance-policy", { method: "PUT", body: values });
}

export function applyBulkMarkup(markupPercent: number) {
  return apiFetch<{ packages_updated: number }>("/api/settings/platform/bulk-markup", {
    method: "POST",
    body: { markup_percent: markupPercent },
  });
}
