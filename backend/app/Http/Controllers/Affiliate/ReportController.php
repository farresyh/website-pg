<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Http\Requests\Affiliate\AffiliateReportRequest;
use App\Services\Affiliate\AffiliateReportService;
use App\Services\Report\ReportService;
use Illuminate\Http\JsonResponse;

/**
 * ADR-149: the affiliate portal Reports page, one read for every section.
 * The affiliate comes from the token (`affiliate.context`), never the request.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly AffiliateReportService $affiliateReports,
        private readonly ReportService $reports,
    ) {}

    public function show(AffiliateReportRequest $request): JsonResponse
    {
        // Strict Y-m-d in 2020–2100, refused as a 422 (the admin's one date gate).
        [$from, $toExclusive] = $this->reports->dateRangeFromDates($request->validated('from'), $request->validated('to'));

        return response()->json($this->affiliateReports->report(
            $request->user()->affiliateOwner(), $from, $toExclusive, $request->validated('compare'),
        ));
    }
}
