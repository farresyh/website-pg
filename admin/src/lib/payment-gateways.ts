import { apiFetch } from "@/lib/api-client";

/**
 * ADR-110 PR-C — CHIP credential `.env`→DB migration, mirrors
 * `lib/suppliers.ts`'s own shape. `api_config` is never present on the
 * wire (backend model keeps it `$hidden`, same SUPP-5 discipline);
 * `has_credentials`/`configured_secret_keys` are the only signal this
 * screen gets about whether a secret is set.
 */
/**
 * ADR-022 2026-12-04 addendum, decision 18: each gateway's adapter declares
 * its fields (PaymentGatewayCredentials); the backend sends them here, so
 * this screen keeps no copy of its own.
 */
export interface PaymentGatewayField {
  key: string;
  label: string;
  secret: boolean;
  placeholder: string | null;
}

export interface PaymentGateway {
  gateway_key: string;
  fields: PaymentGatewayField[];
  has_credentials: boolean;
  configured_secret_keys: string[];
  visible_config: Record<string, string | null>;
  updated_at: string | null;
  /** ADR-022 2026-12-04 addendum, decision 25: "alert if not settled after N days". */
  settlement_alert_days: number;
}

export interface ConnectionProbe {
  connection_ok: boolean;
  error: string | null;
}

export function listPaymentGateways() {
  return apiFetch<PaymentGateway[]>("/api/middleware/payment-gateways");
}

export function updatePaymentGateway(gatewayKey: string, apiConfig: Record<string, string>) {
  return apiFetch<PaymentGateway & { connection_probe: ConnectionProbe }>(
    `/api/middleware/payment-gateways/${gatewayKey}`,
    { method: "PUT", body: { api_config: apiConfig } },
  );
}

export function updateSettlementAlertDays(gatewayKey: string, days: number) {
  return apiFetch<PaymentGateway>(`/api/middleware/payment-gateways/${gatewayKey}/settlement-alert`, {
    method: "PATCH",
    body: { settlement_alert_days: days },
  });
}
