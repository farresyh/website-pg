import { afterEach, test } from "node:test";
import assert from "node:assert/strict";
import { ApiError } from "./api-client.ts";
import { fetchOrWait, waitingText, type AccountingTask } from "./accounting-task.ts";

const realFetch = globalThis.fetch;
afterEach(() => {
  globalThis.fetch = realFetch;
});

const task = (over: Partial<AccountingTask>): { task: AccountingTask } => ({
  task: { id: 7, kind: "preview", status: "pending", requested_at: new Date().toISOString(), started_at: null, error: null, result: null, ...over },
});

/** Answers each request with the next item; an Error is a dropped connection. */
function answers(...items: unknown[]): string[] {
  const urls: string[] = [];
  globalThis.fetch = (async (input: string | URL | Request) => {
    urls.push(String(input).replace(/^https?:\/\/[^/]+/, ""));
    const next = items.shift();
    if (next instanceof Error) throw next;
    return new Response(JSON.stringify(next), { status: 200, headers: { "Content-Type": "application/json" } });
  }) as typeof fetch;
  return urls;
}

test("an ordinary answer is returned as it is", async () => {
  const urls = answers({ net_sen: 5 });

  assert.deepEqual(await fetchOrWait("/api/x"), { net_sen: 5 });
  assert.deepEqual(urls, ["/api/x"]);
});

test("a task is waited for, also over a dropped connection", async () => {
  const seen: string[] = [];
  const urls = answers(task({}), task({ status: "running" }), new TypeError("Failed to fetch"), task({ status: "ready", result: { net_sen: 5 } }));

  const result = await fetchOrWait("/api/x", {}, { pollMs: 1, onWait: (t) => seen.push(t.status) });

  assert.deepEqual(result, { net_sen: 5 });
  assert.deepEqual(seen, ["pending", "running", "running"]);
  assert.deepEqual(urls.slice(1), Array(3).fill("/api/accounting/tasks/7"));
});

test("a failed task throws its own reason", async () => {
  answers(task({}), task({ kind: "close", status: "failed", error: "The figures changed." }));

  await assert.rejects(fetchOrWait("/api/x", {}, { pollMs: 1 }), (err: unknown) => err instanceof ApiError && err.status === 422 && err.message === "The figures changed." && err.payload?.kind === "close");
});

test("leaving the page stops the looking", async () => {
  const urls = answers(task({}), task({}));
  const page = new AbortController();

  await assert.rejects(fetchOrWait("/api/x", {}, { pollMs: 1, signal: page.signal, onWait: () => page.abort() }));
  assert.equal(urls.length, 1);
});

test("the wait says how long it has been", () => {
  const started = new Date(Date.now() - 3 * 60_000).toISOString();

  assert.match(waitingText(task({ kind: "close", status: "running", started_at: started }).task), /The month is being closed.*Running for 3 min\./);
});
