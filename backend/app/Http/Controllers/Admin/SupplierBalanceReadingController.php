<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Services\Report\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-083 2026-12-04 addendum, decision 10: the supplier balance readings
 * on Accounting → Suppliers. Read-only, super_admin, under `/accounting`
 * (bookkeeping), not the Middleware supplier endpoint.
 */
class SupplierBalanceReadingController extends Controller
{
    /** Each supplier's last reading, keyed by supplier id, for the Supplier Funding table. */
    public function latest(): JsonResponse
    {
        $readings = Supplier::query()->apiBacked()->with('latestBalanceReading')->get()
            ->filter(fn (Supplier $s) => $s->latestBalanceReading !== null)
            ->mapWithKeys(fn (Supplier $s) => [$s->id => [
                ...$s->latestBalanceReading->toSummary(),
                'currency' => $s->currency,
                'interval_minutes' => $s->balanceReadingMinutes(),
            ]]);

        return response()->json(['data' => $readings]);
    }

    /** One supplier's readings, newest first, filtered by Malaysia `from`/`to` dates (`Y-m-d`). */
    public function index(Request $request, Supplier $supplier): JsonResponse
    {
        [$from, $toExclusive] = app(ReportService::class)->dateRangeFromDates(self::klDate($request->query('from')), self::klDate($request->query('to')));
        $outcome = in_array($request->query('outcome'), [
            SupplierBalanceReading::OUTCOME_COMPARED, SupplierBalanceReading::OUTCOME_IN_FLIGHT,
            SupplierBalanceReading::OUTCOME_MOVED, SupplierBalanceReading::OUTCOME_FAILED,
        ], true) ? $request->query('outcome') : null;

        $page = SupplierBalanceReading::query()->where('supplier_id', $supplier->id)
            ->when($from, fn ($q) => $q->where('taken_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('taken_at', '<', $toExclusive))
            ->when($outcome, fn ($q) => $q->where('outcome', $outcome))
            ->orderByDesc('id')
            ->paginate(min(100, max(10, (int) $request->query('per_page', 50))));

        return response()->json([
            'supplier' => ['id' => $supplier->id, 'name' => $supplier->name, 'currency' => $supplier->currency, 'interval_minutes' => $supplier->balanceReadingMinutes()],
            'data' => collect($page->items())->map(fn (SupplierBalanceReading $r) => $r->toSummary())->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    private static function klDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
