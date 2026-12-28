"use client";

import { useState } from "react";
import Modal from "@/components/common/Modal";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { notify } from "@/components/ui/toast";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { toSen } from "@/lib/campaigns";
import { formatRm } from "@/lib/money";
import { listSandboxBalances, setSandboxBalance, type SandboxBalance } from "@/lib/sandboxOrders";

/** Mirrors SandboxWallet::MAX_BALANCE_SEN. */
const MAX_SEN = 1_000_000;

function Fields() {
  const list = useListQuery("sandbox-balances", listSandboxBalances);
  const [editing, setEditing] = useState<{ id: number; amount: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const error = listErrorMessage(list.error, "Could not load the test balances.");

  const sen = editing === null ? null : toSen(editing.amount);
  const valid = sen !== null && sen >= 0 && sen <= MAX_SEN;

  async function save(row: SandboxBalance) {
    if (sen === null || !valid) return;
    setSaving(true);
    try {
      const { test_balance_sen } = await setSandboxBalance(row.id, sen);
      list.mutate((rows) => rows.map((r) => (r.id === row.id ? { ...r, test_balance_sen } : r)));
      notify.success("Test balance set", `${row.business_name}: ${formatRm(test_balance_sen)}`);
      setEditing(null);
    } catch (err) {
      notify.error("Could not set the balance", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <>
      <p className="mb-4 text-sm text-ink-muted">
        Play money, kept apart from the real wallet. Each reseller starts with RM 1,000.00. Set it to 0 to see an order refused for a low balance.
      </p>
      {error && <p className="mb-4 rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>}
      <CardTable
        className=""
        loading={list.loading}
        empty={error ? undefined : "No resellers yet."}
        headers={["Reseller", "Test balance"]}
        rows={list.data ?? []}
        cells={(row) => {
          const open = editing?.id === row.id;

          return [
            [
              TD_STRONG,
              <div key="name">
                {row.business_name}
                <p className="text-theme-xs font-normal text-ink-muted">
                  {row.tier_name ?? "No tier, cannot order"}
                  {!row.is_active && " · switched off"}
                </p>
              </div>,
            ],
            [
              `${TD} whitespace-nowrap`,
              open ? (
                // In the same cell, so Save is in view on a phone.
                <span className="flex flex-wrap gap-2">
                  <Input
                    className="w-32"
                    aria-label={`Test balance of ${row.business_name} in RM, up to ${formatRm(MAX_SEN)}`}
                    inputMode="decimal"
                    value={editing.amount}
                    onChange={(e) => setEditing({ id: row.id, amount: e.target.value })}
                  />
                  <Button size="small" disabled={saving || !valid} onClick={() => void save(row)}>Save</Button>
                  <Button size="small" variant="outlined" disabled={saving} onClick={() => setEditing(null)}>Cancel</Button>
                </span>
              ) : (
                <span className="flex flex-wrap items-center gap-3">
                  {formatRm(row.test_balance_sen)}
                  <Button size="small" variant="outlined" aria-label={`Set test balance of ${row.business_name}`} onClick={() => setEditing({ id: row.id, amount: (row.test_balance_sen / 100).toFixed(2) })}>
                    Set
                  </Button>
                </span>
              ),
            ],
          ];
        }}
      />
    </>
  );
}

export default function SandboxBalancesModal({ isOpen, onClose }: { isOpen: boolean; onClose: () => void }) {
  return (
    <Modal open={isOpen} onClose={onClose} title="Test balances" size="2xl">
      {isOpen && <Fields />}
    </Modal>
  );
}
