/**
 * ADR-083 2026-12-29 second addendum, decisions 2 and 3: a bank statement's
 * four figures as typed at the month close. These hints only repeat what the
 * backend's `StatementFigures` refuses, so a slip shows before the close.
 */

export const STATEMENT_FIELDS = ["opening", "in", "out", "closing"] as const;
export type StatementField = (typeof STATEMENT_FIELDS)[number];
export type TypedStatement = Partial<Record<StatementField, string>>;

/** "12.34", "-12.34" or "1,234.50" → sen; NaN otherwise. */
export function signedRmToSen(rm: string): number {
  const text = rm.trim();
  return /^-?(\d+|\d{1,3}(,\d{3})+)(\.\d{1,2})?$/.test(text) ? Math.round(parseFloat(text.replace(/,/g, "")) * 100) : NaN;
}

/** The four figures in sen, or null while one is empty or not an amount. Money in and out are never negative. */
export function statementSen(typed: TypedStatement | undefined): Record<StatementField, number> | null {
  const sen = { opening: 0, in: 0, out: 0, closing: 0 };
  for (const field of STATEMENT_FIELDS) {
    sen[field] = signedRmToSen(typed?.[field] ?? "");
    if (!Number.isFinite(sen[field]) || ((field === "in" || field === "out") && sen[field] < 0)) return null;
  }
  return sen;
}

export type StatementProblem = "opening" | "sum" | "file";

/** The first thing the backend would refuse, or null. */
export function statementProblem(sen: Record<StatementField, number>, lastBalanceSen: number | null, hasFile: boolean): StatementProblem | null {
  if (lastBalanceSen !== null && sen.opening !== lastBalanceSen) return "opening";
  if (sen.opening + sen.in - sen.out !== sen.closing) return "sum";
  if (!hasFile && STATEMENT_FIELDS.some((f) => sen[f] !== 0)) return "file";
  return null;
}
