"use client";

/** Middleware › Sandbox: place a test order and watch it play (ADR-018, ADR-160). */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import PageHeader from "@/components/common/PageHeader";
import { useConfirm } from "@/components/common/useConfirm";
import { StatusText, deliveryStatusSeverity } from "@/components/orders/StatusText";
import CreateSandboxOrderModal from "@/components/sandbox/CreateSandboxOrderModal";
import SandboxBalancesModal from "@/components/sandbox/SandboxBalancesModal";
import SandboxOrderView from "@/components/sandbox/SandboxOrderView";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { notify } from "@/components/ui/toast";
import { useClientSession } from "@/hooks/useClientSession";
import { useDebouncedValue } from "@/hooks/useDebouncedValue";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import { formatRm } from "@/lib/money";
import { deleteAllSandboxOrders, listSandboxOrders, scenarioLabel } from "@/lib/sandboxOrders";
import { getClientSession } from "@/lib/session";

export default function SandboxPage() {
  const router = useRouter();
  const session = useClientSession();

  const [search, setSearch] = useState("");
  const debouncedSearch = useDebouncedValue(search);
  const [pageNumber, setPageNumber] = useState(1);
  // Adjusted during render, not in an effect: a new search starts at page 1.
  const [pagedSearch, setPagedSearch] = useState(debouncedSearch);
  if (pagedSearch !== debouncedSearch) {
    setPagedSearch(debouncedSearch);
    setPageNumber(1);
  }

  const list = useListQuery(session ? JSON.stringify({ debouncedSearch, pageNumber }) : null, () =>
    listSandboxOrders({ search: debouncedSearch || undefined, page: pageNumber }),
  );
  const page = list.data;
  const listError = listErrorMessage(list.error, "Could not load the test orders.");

  const [openId, setOpenId] = useState<number | null>(null);
  const [creating, setCreating] = useState(false);
  const [settingBalances, setSettingBalances] = useState(false);
  const { ask, confirmDialog } = useConfirm();

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function closeOrder() {
    setOpenId(null);
    list.reload();
  }

  function askDeleteAll() {
    ask({
      title: "Delete all our test orders?",
      body: "Every test order placed here goes, with its delivery log. Real orders, the test balances and orders placed with a partner's own test key are not touched.",
      confirmLabel: "Delete all",
      danger: true,
      onConfirm: async () => {
        try {
          await deleteAllSandboxOrders();
          notify.success("Test orders deleted");
          setPageNumber(1);
          list.reload();
        } catch (err) {
          notify.error("Could not delete them", err instanceof ApiError ? err.message : "Action failed.");
        }
      },
    });
  }

  if (openId !== null) return <SandboxOrderView key={openId} orderId={openId} onClose={closeOrder} />;

  return (
    <div>
      <PageHeader
        title="Sandbox"
        description="Test orders that go through the real order steps, with a pretend supplier and play money. They never reach a supplier, the real wallets, the reports or a customer, and are deleted after 30 days."
        updatedAt={list.updatedAt}
        onRefresh={list.reload}
      >
        <Button size="small" variant="outlined" onClick={() => setSettingBalances(true)}>
          Test balances
        </Button>
        <Button size="small" onClick={() => setCreating(true)}>
          <PlusIcon />
          Create test order
        </Button>
      </PageHeader>

      {listError && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{listError}</p>}

      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div className="w-full sm:w-80">
          <Input className="w-full" aria-label="Search by order number" placeholder="Search by order number" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        {(page?.total ?? 0) > 0 && (
          <Button size="small" variant="outlined" severity="danger" onClick={askDeleteAll}>
            Delete all
          </Button>
        )}
      </div>

      <CardTable
        className=""
        loading={list.loading}
        empty={listError ? undefined : debouncedSearch ? "No test order matches this search." : "No test orders yet. Create one to see how an order plays out."}
        headers={["Order", "Game", "Paid by", "Amount", "Playing", "Delivery", "Actions"]}
        rows={page?.data ?? []}
        cells={(order) => [
          [
            `${TD_STRONG} whitespace-nowrap`,
            <div key="order">
              {order.order_number}
              <p className="text-theme-xs font-normal text-ink-muted">{formatDateTime(order.created_at)}</p>
            </div>,
          ],
          [
            TD,
            <div key="game" className="min-w-32">
              {order.game?.name ?? "—"}
              {order.package && <p className="text-theme-xs">{order.package.name}</p>}
            </div>,
          ],
          [TD, <div key="payer" className="min-w-28">{order.wallet_reseller?.business_name ?? "Storefront"}
              {order.placed_via === "reseller_api" && <p className="text-theme-xs">Their own test key</p>}</div>],
          [`${TD} whitespace-nowrap`, formatRm(order.final_amount)],
          [TD, <div key="scenario" className="min-w-32">{scenarioLabel(order.sandbox?.scenario)}</div>],
          ["px-5 py-4 whitespace-nowrap", <StatusText key="status" severity={deliveryStatusSeverity[order.delivery_status]}>{order.delivery_status.replaceAll("_", " ")}</StatusText>],
          ["px-5 py-4", <Button key="view" size="small" variant="outlined" aria-label={`View ${order.order_number}`} onClick={() => setOpenId(order.id)}>View</Button>],
        ]}
      />

      {page && page.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-sm text-ink-muted">
          <span>Page {page.current_page} of {page.last_page} ({page.total} total)</span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page.current_page <= 1} onClick={() => setPageNumber((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={page.current_page >= page.last_page} onClick={() => setPageNumber((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}

      <CreateSandboxOrderModal
        isOpen={creating}
        onClose={() => setCreating(false)}
        onCreated={(order) => {
          setCreating(false);
          setOpenId(order.id);
        }}
      />
      <SandboxBalancesModal isOpen={settingBalances} onClose={() => setSettingBalances(false)} />
      {confirmDialog}
    </div>
  );
}
