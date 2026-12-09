<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateChartOfAccountsRequest;
use App\Models\PlatformSettings;
use App\Services\Accounting\ChartOfAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** ADR-083 2026-12-09 addendum, decisions 8 and 25: Accounting → Chart of accounts (Super Admin). */
class ChartOfAccountsController extends Controller
{
    public function show(ChartOfAccounts $chart): JsonResponse
    {
        return response()->json([
            'accounts' => $chart->accounts(),
            'financial_year_end_month' => PlatformSettings::current()->financial_year_end_month,
        ]);
    }

    public function update(UpdateChartOfAccountsRequest $request, ChartOfAccounts $chart): JsonResponse
    {
        DB::transaction(function () use ($request, $chart) {
            $chart->save($request->validated('accounts'), $request->user()->id);
            PlatformSettings::current()->update(['financial_year_end_month' => $request->validated('financial_year_end_month')]);
        });
        Log::info('Chart of accounts updated', ['changes' => $request->validated(), 'admin_user_id' => $request->user()->id]);

        return $this->show($chart);
    }
}
