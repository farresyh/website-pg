"use client";

import { useState, type ReactNode } from "react";
import Link from "next/link";
import { useConfirm } from "@/components/common/useConfirm";
import { StatusText } from "@/components/orders/StatusText";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SimpleSelect } from "@/components/ui/select";
import { ApiError } from "@/lib/api-client";
import {
  TEST_ORDER_CASES,
  runSupplierTest,
  type SupplierTestCall,
  type SupplierTestResult,
  type TestableSupplier,
  type TestOrderCase,
} from "@/lib/developer-tools";

const OUTCOME: Record<SupplierTestResult["outcome"], { label: string; severity: string }> = {
  success: { label: "Success", severity: "success" },
  pending: { label: "Waiting for the final answer", severity: "info" },
  failure: { label: "Failed", severity: "danger" },
};

function TestCard({ title, hint, children }: { title: string; hint: string; children: ReactNode }) {
  return (
    <section className="flex flex-col gap-4 rounded-lg border border-border bg-surface p-5">
      <div>
        <h2 className="text-section-title font-semibold text-ink">{title}</h2>
        <p className="mt-1 text-sm text-ink-muted">{hint}</p>
      </div>
      <div className="mt-auto space-y-3">{children}</div>
    </section>
  );
}

/** Everything that can be tried on one supplier, and its last answer. Keyed by supplier, so an answer never outlives it. */
export default function SupplierTestPanel({ supplier }: { supplier: TestableSupplier }) {
  const [search, setSearch] = useState("");
  const [testCase, setTestCase] = useState<TestOrderCase>("success");
  const [running, setRunning] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [last, setLast] = useState<{ call: SupplierTestCall; result: SupplierTestResult } | null>(null);
  const { ask, confirmDialog } = useConfirm();

  async function run(call: SupplierTestCall) {
    setRunning(true);
    setError(null);
    try {
      setLast({ call, result: await runSupplierTest(supplier.id, call) });
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not run this test.");
    } finally {
      setRunning(false);
    }
  }

  if (!supplier.is_configured) {
    return (
      <p className="rounded-lg bg-warning-surface px-4 py-3 text-sm text-warning-ink">
        {supplier.name} is not fully set up, so there is nothing to test yet. Fill in its details on the Suppliers page first.
      </p>
    );
  }

  const waiting = last?.call.call === "test_order" && last.result.outcome === "pending" && last.result.reference !== null ? { call: last.call, reference: last.result.reference } : null;

  return (
    <>
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <TestCard title="Balance" hint="Asks for our balance. The quickest way to see that the connection and the key work.">
          <Button size="small" disabled={running} onClick={() => void run({ call: "balance" })}>Check balance</Button>
        </TestCard>

        <TestCard title="Price list" hint="Shows what the supplier says now, before our price sync. It counts towards the supplier's limit for that sync, so do not repeat it quickly.">
          <div>
            <Label htmlFor="tester_search">Code or name (optional)</Label>
            <Input id="tester_search" placeholder="Mobile Legends" value={search} onChange={(e) => setSearch(e.target.value)} />
          </div>
          <Button size="small" disabled={running} onClick={() => void run({ call: "products", search: search.trim() || undefined })}>Get price list</Button>
        </TestCard>

        {supplier.has_test_order ? (
          <TestCard title="Test order" hint={`Sends ${supplier.name}'s own test product in test mode. Customers' orders are not affected, and no real product can be chosen here.`}>
            <div>
              <Label htmlFor="tester_case">What should happen</Label>
              <SimpleSelect id="tester_case" value={testCase} onChange={(v) => setTestCase(v as TestOrderCase)} options={TEST_ORDER_CASES} />
            </div>
            <Button
              size="small"
              disabled={running}
              onClick={() =>
                ask({
                  title: `Send a test order to ${supplier.name}?`,
                  body: "This is a real message to the supplier, with its test product in test mode. The first time, check the balance before and after: it should stay the same.",
                  confirmLabel: "Send test order",
                  onConfirm: () => run({ call: "test_order", case: testCase }),
                })
              }
            >
              Send test order…
            </Button>
          </TestCard>
        ) : (
          <TestCard title="Test order" hint={`${supplier.name} has no test product, so an order from here would be a real one. Use the Sandbox to test how our side handles an order.`}>
            <Link href="/middleware/sandbox" className="text-sm font-medium text-cyan-ink hover:underline">Open the Sandbox</Link>
          </TestCard>
        )}
      </div>

      <div aria-live="polite">
        {running && <p className="mt-6 text-sm text-ink-muted">Asking {supplier.name}…</p>}
        {error && <p className="mt-6 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
        {last && !running && (
          <section className="mt-6 rounded-lg border border-border bg-surface p-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-muted">
                <h2 className="text-section-title font-semibold text-ink">Answer</h2>
                <StatusText severity={OUTCOME[last.result.outcome].severity}>{OUTCOME[last.result.outcome].label}</StatusText>
                <span>{(last.result.duration_ms / 1000).toFixed(1)} s</span>
                {last.result.reference && <span className="font-mono text-theme-xs">{last.result.reference}</span>}
              </div>
              <div className="flex items-center gap-3">
                {waiting && (
                  <Button size="small" variant="outlined" onClick={() => void run({ ...waiting.call, reference: waiting.reference })}>Ask again</Button>
                )}
                <Link href="/middleware/request-logs" className="text-sm font-medium text-cyan-ink hover:underline">Request Logs</Link>
              </div>
            </div>
            {waiting && <p className="mt-3 text-sm text-ink-muted">The supplier answers later. Wait a minute, then ask again about the same order.</p>}
            {last.result.error_message && (
              <p className="mt-3 text-sm text-danger-ink">
                {last.result.error_message}{last.result.error_code && ` (${last.result.error_code})`}
              </p>
            )}
            {last.result.data !== null && (
              <pre className="mt-4 max-h-96 overflow-auto rounded-lg bg-subtle p-4 font-mono text-theme-xs text-ink">{JSON.stringify(last.result.data, null, 2)}</pre>
            )}
          </section>
        )}
      </div>
      {confirmDialog}
    </>
  );
}
