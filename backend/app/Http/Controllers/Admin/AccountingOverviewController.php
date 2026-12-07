<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Accounting\AccountingOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ADR-083 2026-12-07 addendum — the Accounting Overview, read-only. */
class AccountingOverviewController extends Controller
{
    public function show(Request $request, AccountingOverviewService $overview): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', Rule::in(range(1, 12))],
        ]);

        return response()->json($overview->forMonth((int) $validated['year'], (int) $validated['month']));
    }
}
