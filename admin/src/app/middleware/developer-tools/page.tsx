"use client";

/** Middleware › API Tester (ADR-054, 2026-12-28 addendum). */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import PageHeader from "@/components/common/PageHeader";
import SupplierTestPanel from "@/components/developer-tools/SupplierTestPanel";
import { Label } from "@/components/ui/label";
import { SimpleSelect } from "@/components/ui/select";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { listTestableSuppliers } from "@/lib/developer-tools";
import { getClientSession } from "@/lib/session";

export default function DeveloperToolsPage() {
  const router = useRouter();
  const session = useClientSession();
  const [pickedId, setPickedId] = useState<string | null>(null);

  const list = useListQuery(session ? "testable-suppliers" : null, listTestableSuppliers);
  const suppliers = list.data ?? [];
  const error = listErrorMessage(list.error, "Could not load the suppliers.");
  const supplier = suppliers.find((s) => String(s.id) === pickedId) ?? suppliers.find((s) => s.is_configured) ?? suppliers[0];

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return (
    <div>
      <PageHeader
        title="API Tester"
        description="Asks a supplier directly and shows its answer, to find out whether a problem is on their side or ours. It cannot place a real order. To test how our own system handles an order, use the Sandbox."
        updatedAt={list.updatedAt}
        onRefresh={list.reload}
      />

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
      {list.data?.length === 0 && <p className="text-sm text-ink-muted">No supplier with an API yet.</p>}

      {supplier && (
        <>
          <div className="mb-6 max-w-sm">
            <Label htmlFor="tester_supplier">Supplier</Label>
            <SimpleSelect
              id="tester_supplier"
              value={String(supplier.id)}
              onChange={setPickedId}
              options={suppliers.map((s) => ({ value: String(s.id), label: `${s.name}${s.is_active ? "" : " (switched off)"}` }))}
            />
          </div>
          <SupplierTestPanel key={supplier.id} supplier={supplier} />
        </>
      )}
    </div>
  );
}
