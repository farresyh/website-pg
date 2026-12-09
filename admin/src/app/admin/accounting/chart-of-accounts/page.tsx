"use client";

/**
 * ADR-083 2026-12-09 addendum, decisions 8 and 25: the codes and names the
 * accountant's books use for each account the close journal posts to, and
 * the financial year end. Accounts are fixed in code (each needs a posting
 * rule); only their labels change here, so a frozen journal never moves.
 */

import { useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { SimpleSelect } from "@/components/ui/select";
import { notify } from "@/components/ui/toast";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import {
  ACCOUNT_TYPES,
  CODE_MAX,
  getChartOfAccounts,
  saveChartOfAccounts,
  type ChartOfAccounts,
  type LedgerAccount,
} from "@/lib/chart-of-accounts";
import {
  ErrorNote,
  PageHeader,
  TD,
  TH,
  TableCard,
} from "@/components/accounting/kit";
import { Pending } from "@/components/reports/ReportKit";

const MONTHS = [
  "January",
  "February",
  "March",
  "April",
  "May",
  "June",
  "July",
  "August",
  "September",
  "October",
  "November",
  "December",
];

type Draft = Record<string, { code: string; name: string }>;

export default function ChartOfAccountsPage() {
  const router = useRouter();
  const [chart, setChart] = useState<ChartOfAccounts | null>(null);
  const [draft, setDraft] = useState<Draft>({});
  const [yearEnd, setYearEnd] = useState(12);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  function load(data: ChartOfAccounts) {
    setChart(data);
    setDraft(
      Object.fromEntries(
        data.accounts.map((a) => [a.key, { code: a.code, name: a.name }]),
      ),
    );
    setYearEnd(data.financial_year_end_month);
  }

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    getChartOfAccounts()
      .then(load)
      .catch((err: unknown) =>
        setError(
          err instanceof ApiError
            ? err.message
            : "Could not load the chart of accounts.",
        ),
      );
  }, [router]);

  const changed = useMemo(
    () =>
      (chart?.accounts ?? []).filter(
        (a) =>
          draft[a.key] &&
          (draft[a.key].code !== a.code || draft[a.key].name !== a.name),
      ),
    [chart, draft],
  );
  const dirty =
    changed.length > 0 ||
    (chart !== null && yearEnd !== chart.financial_year_end_month);

  async function save() {
    setSaving(true);
    setError(null);
    try {
      load(
        await saveChartOfAccounts(
          changed.map((a) => ({ key: a.key, ...draft[a.key] })),
          yearEnd,
        ),
      );
      notify.success("Chart of accounts saved");
    } catch (err) {
      setError(
        err instanceof ApiError
          ? err.message
          : "Could not save the chart of accounts.",
      );
    } finally {
      setSaving(false);
    }
  }

  if (!chart) {
    return error ? <ErrorNote>{error}</ErrorNote> : <Pending error={null} />;
  }

  const edit = (key: string, field: "code" | "name", value: string) =>
    setDraft((d) => ({ ...d, [key]: { ...d[key], [field]: value } }));

  return (
    <div>
      <PageHeader
        title="Chart of accounts"
        back={{ href: "/admin/accounting", label: "Accounting" }}
        actions={
          <Button onClick={save} disabled={!dirty || saving}>
            {saving ? "Saving…" : "Save"}
          </Button>
        }
      >
        The codes and names the accountant&apos;s books use for each account in
        the month-end journal. Accounts are fixed by the system; a code is 1 to{" "}
        {CODE_MAX} characters and used once. A change relabels every pack drawn
        after it and never moves an amount.
      </PageHeader>

      {error && <ErrorNote className="mb-4">{error}</ErrorNote>}

      <TableCard className="mb-6 p-5">
        <label
          htmlFor="year-end"
          className="block text-theme-sm font-medium text-ink"
        >
          Financial year end
        </label>
        <p className="mb-2 text-theme-xs text-ink-muted">
          The last day of this month. Ask the company secretary before changing
          it.
        </p>
        <div className="max-w-xs">
          <SimpleSelect
            id="year-end"
            value={String(yearEnd)}
            onChange={(v) => setYearEnd(Number(v))}
            options={MONTHS.map((m, i) => ({
              value: String(i + 1),
              label: `31 ${m}`
                .replace(/^31 (February)$/, "28/29 $1")
                .replace(/^31 (April|June|September|November)$/, "30 $1"),
            }))}
            className="w-full"
          />
        </div>
      </TableCard>

      {ACCOUNT_TYPES.map(({ type, label }) => (
        <AccountSection
          key={type}
          title={label}
          accounts={chart.accounts.filter((a) => a.type === type)}
          draft={draft}
          onEdit={edit}
        />
      ))}
    </div>
  );
}

function AccountSection({
  title,
  accounts,
  draft,
  onEdit,
}: {
  title: string;
  accounts: LedgerAccount[];
  draft: Draft;
  onEdit: (key: string, field: "code" | "name", value: string) => void;
}) {
  return (
    <div className="mb-6">
      <h2 className="mb-2 text-theme-sm font-semibold text-ink">{title}</h2>
      <TableCard>
        <DataTable data={accounts} dataKey="key">
          <DataTableTableContainer>
            <DataTableTable>
              <DataTableTHead className="border-b border-border">
                <DataTableTHeadRow>
                  <DataTableTHeadCell className={`${TH} w-40`}>
                    Code
                  </DataTableTHeadCell>
                  <DataTableTHeadCell className={TH}>Name</DataTableTHeadCell>
                  <DataTableTHeadCell className={TH}>
                    Default
                  </DataTableTHeadCell>
                </DataTableTHeadRow>
              </DataTableTHead>
              <DataTableTBody className="divide-y divide-border">
                {({ item }) => {
                  const a = item as unknown as LedgerAccount;
                  const d = draft[a.key];
                  const isDefault =
                    d.code === a.default_code && d.name === a.default_name;
                  return (
                    <DataTableRow key={a.key}>
                      <DataTableCell className={TD}>
                        <Input
                          aria-label={`Code for ${a.default_name}`}
                          value={d.code}
                          maxLength={CODE_MAX}
                          onChange={(e) =>
                            onEdit(a.key, "code", e.target.value)
                          }
                          className="w-32"
                        />
                      </DataTableCell>
                      <DataTableCell className={TD}>
                        <Input
                          aria-label={`Name for ${a.default_name}`}
                          value={d.name}
                          maxLength={100}
                          onChange={(e) =>
                            onEdit(a.key, "name", e.target.value)
                          }
                          className="w-full"
                        />
                      </DataTableCell>
                      <DataTableCell className={TD}>
                        {isDefault ? (
                          <span>Default</span>
                        ) : (
                          <Button
                            size="small"
                            variant="text"
                            onClick={() => {
                              onEdit(a.key, "code", a.default_code);
                              onEdit(a.key, "name", a.default_name);
                            }}
                          >
                            Use {a.default_code} · {a.default_name}
                          </Button>
                        )}
                      </DataTableCell>
                    </DataTableRow>
                  );
                }}
              </DataTableTBody>
            </DataTableTable>
          </DataTableTableContainer>
        </DataTable>
      </TableCard>
    </div>
  );
}
