<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountingTask;
use App\Services\Accounting\AccountingTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** ADR-083 2026-12-29 addendum, decision 15: how accounting work in the background is getting on, and its file. */
class AccountingTaskController extends Controller
{
    public function show(AccountingTask $task, AccountingTaskService $tasks): JsonResponse
    {
        return response()->json(['task' => self::payload($tasks->current($task))]);
    }

    public function file(AccountingTask $task): StreamedResponse
    {
        abort_unless($task->status === AccountingTask::READY && $task->path !== null, 404);

        return Storage::disk(config('filesystems.accounting_disk'))->download($task->path, $task->filename, ['Cache-Control' => 'private, no-store']);
    }

    /** The answer of an endpoint whose work moved to the background. */
    public static function accepted(AccountingTask $task): JsonResponse
    {
        return response()->json(['task' => self::payload($task)], 202);
    }

    /** @return array<string, mixed> */
    private static function payload(AccountingTask $task): array
    {
        return [
            'id' => $task->id,
            'kind' => $task->kind,
            'status' => $task->status,
            'requested_at' => $task->created_at->toIso8601String(),
            'started_at' => $task->started_at?->toIso8601String(),
            'error' => $task->error,
            'result' => $task->status === AccountingTask::READY ? $task->result : null,
        ];
    }
}
