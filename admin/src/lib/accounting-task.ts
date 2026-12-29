/**
 * ADR-083 2026-12-29 addendum, decision 15: a long accounting job answers 202
 * with a task instead of the result. These wait for it, so a page asks for the
 * same thing either way. A small month never gets a task.
 */

import { ApiError, apiFetch, apiRequest, saveBlob } from "./api-client.ts";

export interface AccountingTask {
  id: number;
  kind: "preview" | "overview" | "close" | "export" | "statement";
  status: "pending" | "running" | "ready" | "failed";
  requested_at: string;
  started_at: string | null;
  error: string | null;
  result: unknown;
}

export interface WaitOptions {
  /** Called on every look, while the task is not finished. */
  onWait?: (task: AccountingTask) => void;
  /** Aborted when the page is left; the work itself carries on. */
  signal?: AbortSignal;
  pollMs?: number;
}

/** A look that fails (a dropped connection, a deploy) is not the job failing. */
const LOST_LOOKS = 10;

/** Resolves with the finished task; throws ApiError with the task's own reason when it failed. */
export async function waitForTask(first: AccountingTask, { onWait, signal, pollMs = 2000 }: WaitOptions = {}): Promise<AccountingTask> {
  let task = first;
  let lost = 0;
  while (task.status === "pending" || task.status === "running") {
    onWait?.(task);
    await new Promise((resolve) => setTimeout(resolve, pollMs));
    signal?.throwIfAborted();
    try {
      task = (await apiFetch<{ task: AccountingTask }>(`/api/accounting/tasks/${task.id}`, { signal })).task;
      lost = 0;
    } catch (err) {
      signal?.throwIfAborted();
      const answered = err instanceof ApiError && err.status >= 400 && err.status < 500;
      if (answered || ++lost >= LOST_LOOKS) throw err;
    }
  }
  if (task.status === "failed") {
    throw new ApiError(422, "accounting_task_failed", task.error ?? "The work could not be finished.", { kind: task.kind });
  }
  return task;
}

const isTask = (value: unknown): value is { task: AccountingTask } =>
  typeof value === "object" && value !== null && "task" in value && typeof (value as { task: { id?: unknown } | null }).task?.id === "number";

/** apiFetch, waiting when the answer is a task. */
export async function fetchOrWait<T>(path: string, init: Parameters<typeof apiFetch>[1] = {}, wait: WaitOptions = {}): Promise<T> {
  const answer = await apiFetch<T | { task: AccountingTask }>(path, { ...init, signal: wait.signal });
  return isTask(answer) ? ((await waitForTask(answer.task, wait)).result as T) : answer;
}

/** apiDownload, waiting when the file is made in the background. */
export async function downloadOrWait(path: string, filename: string, wait: WaitOptions = {}): Promise<void> {
  let response = await apiRequest(path, { signal: wait.signal });
  if (response.status === 202) {
    const task = await waitForTask(((await response.json()) as { task: AccountingTask }).task, wait);
    response = await apiRequest(`/api/accounting/tasks/${task.id}/file`, { signal: wait.signal });
  }
  saveBlob(await response.blob(), filename);
}

/** What to tell the person waiting. */
export function waitingText(task: AccountingTask): string {
  const what = { preview: "The figures are being added up", overview: "The figures are being added up", close: "The month is being closed", export: "The file is being made", statement: "The statement is being made" }[task.kind];
  const minutes = Math.floor((Date.now() - new Date(task.started_at ?? task.requested_at).getTime()) / 60_000);
  const since = minutes < 1 ? "" : ` ${task.status === "pending" ? "Waiting" : "Running"} for ${minutes} min.`;
  return task.status === "pending" ? `Waiting for the server to start.${since}` : `${what} in the background; this can take a few minutes.${since}`;
}
