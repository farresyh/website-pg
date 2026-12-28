import { apiFetch } from "@/lib/api-client";

/**
 * Middleware › API Tester (ADR-054, 2026-12-28 addendum): reads from a
 * supplier, and Digiflazz's own test order. It cannot place a real order.
 */
export interface TestableSupplier {
  id: number;
  name: string;
  is_active: boolean;
  is_configured: boolean;
  has_test_order: boolean;
}

export type TestOrderCase = "success" | "failed" | "pending_success" | "pending_failed";

export const TEST_ORDER_CASES: { value: TestOrderCase; label: string }[] = [
  { value: "success", label: "Delivered at once" },
  { value: "failed", label: "Failed at once" },
  { value: "pending_success", label: "Waits, then delivered" },
  { value: "pending_failed", label: "Waits, then failed" },
];

export type SupplierTestCall =
  | { call: "balance" }
  | { call: "products"; search?: string }
  | { call: "test_order"; case: TestOrderCase; reference?: string };

export interface SupplierTestResult {
  outcome: "success" | "pending" | "failure";
  duration_ms: number;
  /** Of the test order, to ask about it again. */
  reference: string | null;
  data: unknown;
  error_code: string | null;
  error_message: string | null;
}

export const listTestableSuppliers = () => apiFetch<{ data: TestableSupplier[] }>("/api/middleware/developer-tools").then((r) => r.data);

export const runSupplierTest = (supplierId: number, call: SupplierTestCall) =>
  apiFetch<SupplierTestResult>("/api/middleware/developer-tools/run", { method: "POST", body: { supplier_id: supplierId, ...call } });
