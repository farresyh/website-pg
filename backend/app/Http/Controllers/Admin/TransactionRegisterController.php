<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Accounting\TransactionRegisterCsv;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Report\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-083 decision 9 (+ 2026-09-28 addendum) — read-only, "nothing is
 * ever lost" view across the five money-moving row kinds
 * `TransactionRegisterService` projects. No calculation lives here,
 * same posture as `ReportController`.
 */
class TransactionRegisterController extends Controller
{
    public function __construct(private readonly TransactionRegisterService $register) {}

    /** `type` filters to one row kind; `page`/`per_page` back real backend pagination (2026-09-28 addendum — was unpaginated before). */
    public function index(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);
        $type = $request->filled('type') ? $request->query('type') : null;
        $page = (int) $request->query('page', 1);
        $perPage = (int) $request->query('per_page', 20);

        return response()->json($this->register->paginate($from, $toExclusive, $type, $page, $perPage));
    }

    public function export(Request $request): StreamedResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);
        $type = $request->filled('type') ? $request->query('type') : null;
        $rows = $this->register->rows($from, $toExclusive, $type);

        $csv = TransactionRegisterCsv::make($rows);

        return response()->streamDownload(fn () => print ($csv), 'transaction-register.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * `from`/`to` are plain `Y-m-d` query params, both optional — an
     * absent bound means "no limit on that side", never "today".
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function rangeFromRequest(Request $request): array
    {
        return app(ReportService::class)->dateRangeFromDates(self::klDate($request->query('from')), self::klDate($request->query('to')));
    }

    /**
     * Item 63 (2026-10-04): `from`/`to` are KL calendar dates — the same
     * day bounds Reports and Orders use (`ReportService::dateRangeFromDates()`,
     * exclusive upper bound). They used to be parsed as UTC days, cutting
     * at 08:00 KL. A malformed value means "no bound".
     */
    private static function klDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
