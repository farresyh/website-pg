import assert from "node:assert/strict";
import { test } from "node:test";
import { signedRmToSen, statementProblem, statementSen } from "./statement-figures.ts";

const typed = (opening: string, moneyIn: string, out: string, closing: string) => ({ opening, in: moneyIn, out, closing });

test("an amount is read as a bank prints it", () => {
  assert.deepEqual([signedRmToSen("53,395.46"), signedRmToSen("-12.30"), signedRmToSen("0")], [5_339_546, -1_230, 0]);
  assert.ok([signedRmToSen("5,33.00"), signedRmToSen(""), signedRmToSen("1.234")].every(Number.isNaN));
});

test("the four figures are waited for, and money in or out is never negative", () => {
  assert.equal(statementSen({ opening: "1", in: "2" }), null);
  assert.equal(statementSen(typed("1", "-2", "0", "-1")), null);
  assert.deepEqual(statementSen(typed("1", "2", "0", "3")), { opening: 100, in: 200, out: 0, closing: 300 });
});

test("the hint is the refusal the backend would give first", () => {
  const sen = { opening: 1_000, in: 500, out: 200, closing: 1_300 };
  assert.equal(statementProblem(sen, 1_001, true), "opening");
  assert.equal(statementProblem({ ...sen, closing: 101_300 }, 1_000, true), "sum");
  assert.equal(statementProblem(sen, 1_000, false), "file");
  assert.equal(statementProblem(sen, null, true), null);
  assert.equal(statementProblem({ opening: 0, in: 0, out: 0, closing: 0 }, 0, false), null);
});
