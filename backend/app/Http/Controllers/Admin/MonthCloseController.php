<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CloseAccountingMonthRequest;
use App\Http\Requests\Admin\SaveCashAccountRequest;
use App\Http\Requests\Admin\VoidBudgetEnvelopePostingRequest;
use App\Models\AccountingPeriodClose;
use App\Models\AccountingTask;
use App\Models\CashAccount;
use App\Models\MonthEndPack;
use App\Services\Accounting\AccountingTaskService;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthEndPackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** ADR-083 2026-10-10 addendum, decisions 9–14 — the month close on the Monthly Summary page. */
class MonthCloseController extends Controller
{
    public function __construct(private readonly MonthCloseService $closes, private readonly AccountingTaskService $tasks) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', Rule::in(range(1, 12))],
        ]);

        $period = ['year' => (int) $validated['year'], 'month' => (int) $validated['month']];

        // ADR-083 2026-12-29 addendum, decision 15: a close under way is what this month shows; a long history is read in the background.
        if (($closing = $this->tasks->closeUnderWay(...$period)) !== null) {
            return AccountingTaskController::accepted($closing);
        }
        if (AccountingTaskService::longHistory()) {
            return AccountingTaskController::accepted($this->tasks->request(AccountingTask::PREVIEW, $period, $request->user()->id));
        }

        return response()->json($this->tasks->preview(...$period));
    }

    public function store(CloseAccountingMonthRequest $request): JsonResponse
    {
        $data = $request->validated();
        $period = ['year' => (int) $data['year'], 'month' => (int) $data['month']];

        if ($this->tasks->closeUnderWay(...$period) !== null || AccountingTaskService::longHistory()) {
            return AccountingTaskController::accepted($this->tasks->request(AccountingTask::CLOSE, [...$data, ...$period], $request->user()->id));
        }

        return response()->json(['close' => $this->tasks->close($data, $request->user()->id)], 201);
    }

    /** Same shape as voiding a posting: a required reason. */
    public function reopen(VoidBudgetEnvelopePostingRequest $request, AccountingPeriodClose $close): JsonResponse
    {
        $close = $this->closes->reopen($close, $request->validated('reason'), $request->user()->id);

        Log::warning('Accounting month close reopened', [
            'close_id' => $close->id,
            'period_month' => $close->period_month->toDateString(),
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json(['close' => $close]);
    }

    public function storeCashAccount(SaveCashAccountRequest $request): JsonResponse
    {
        return response()->json(['cash_account' => CashAccount::query()->create($request->validated())], 201);
    }

    public function updateCashAccount(SaveCashAccountRequest $request, CashAccount $cashAccount): JsonResponse
    {
        $cashAccount->update($request->validated());

        return response()->json(['cash_account' => $cashAccount->fresh()]);
    }

    /** ADR-083 2026-11-25 addendum, decision 1: build the closed month's pack again, as the next version. */
    public function rebuildPack(AccountingPeriodClose $close, MonthEndPackService $packs): JsonResponse
    {
        if ($close->voided_at !== null) {
            throw ValidationException::withMessages(['close' => ['This month close was reopened; close the month again to get a new pack.']]);
        }

        return response()->json(['pack' => $packs->request($close, 'Rebuilt from Month Close')], 201);
    }

    public function downloadPack(MonthEndPack $pack): StreamedResponse
    {
        if ($pack->status !== MonthEndPack::READY) {
            abort(404);
        }

        return Storage::disk(config('filesystems.accounting_disk'))->download($pack->path, basename($pack->path));
    }
}
