<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountingTask;
use App\Services\Accounting\AccountingOverviewService;
use App\Services\Accounting\AccountingTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ADR-083 2026-12-07 addendum — the Accounting Overview, read-only. */
class AccountingOverviewController extends Controller
{
    public function show(Request $request, AccountingOverviewService $overview, AccountingTaskService $tasks): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', Rule::in(range(1, 12))],
        ]);

        $period = ['year' => (int) $validated['year'], 'month' => (int) $validated['month']];
        if (AccountingTaskService::longHistory()) {
            return AccountingTaskController::accepted($tasks->request(AccountingTask::OVERVIEW, $period, $request->user()->id));
        }

        return response()->json($overview->forMonth(...$period));
    }
}
