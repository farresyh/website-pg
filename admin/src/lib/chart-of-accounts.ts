import { apiFetch } from "@/lib/api-client";

/** ADR-083 2026-12-09 addendum, decision 9: the account types, in the order the page lists them. */
export const ACCOUNT_TYPES = [
  { type: "asset", label: "Assets" },
  { type: "liability", label: "Liabilities" },
  { type: "equity", label: "Equity" },
  { type: "income", label: "Income" },
  { type: "cost_of_sales", label: "Cost of sales" },
  { type: "expense", label: "Expenses" },
] as const;

export type AccountType = (typeof ACCOUNT_TYPES)[number]["type"];

/** One account the close journal posts to; code and name are what the accountant set, or the defaults. */
export interface LedgerAccount {
  key: string;
  type: AccountType;
  code: string;
  name: string;
  default_code: string;
  default_name: string;
}

export interface ChartOfAccounts {
  accounts: LedgerAccount[];
  /** 1–12: the financial year ends on this month's last day (decision 25). */
  financial_year_end_month: number;
}

/** SQL Account's limit, mirrored from `ChartOfAccounts::CODE_MAX`. */
export const CODE_MAX = 10;

export function getChartOfAccounts(): Promise<ChartOfAccounts> {
  return apiFetch<ChartOfAccounts>("/api/accounting/chart-of-accounts");
}

export function saveChartOfAccounts(accounts: Pick<LedgerAccount, "key" | "code" | "name">[], financialYearEndMonth: number): Promise<ChartOfAccounts> {
  return apiFetch<ChartOfAccounts>("/api/accounting/chart-of-accounts", {
    method: "PUT",
    body: { accounts, financial_year_end_month: financialYearEndMonth },
  });
}
