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
  /** Y-m-d: the first financial year's last day; each later year ends 12 months after (decision 25). */
  first_financial_year_end: string;
  /** Every month end allowed: from September 2026 to 18 months after incorporation. */
  first_financial_year_end_choices: string[];
}

/** SQL Account's limit, mirrored from `ChartOfAccounts::CODE_MAX`. */
export const CODE_MAX = 10;

export function getChartOfAccounts(): Promise<ChartOfAccounts> {
  return apiFetch<ChartOfAccounts>("/api/accounting/chart-of-accounts");
}

export function saveChartOfAccounts(
  accounts: Pick<LedgerAccount, "key" | "code" | "name">[],
  firstFinancialYearEnd: string,
): Promise<ChartOfAccounts> {
  return apiFetch<ChartOfAccounts>("/api/accounting/chart-of-accounts", {
    method: "PUT",
    body: { accounts, first_financial_year_end: firstFinancialYearEnd },
  });
}
