<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Services\Affiliate\AffiliateStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ADR-152 decision 7: the caller's own Commission Statements on the Withdrawal page. */
class StatementController extends Controller
{
    public function __construct(private readonly AffiliateStatementService $statements) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => array_map(
                fn (string $month) => ['month' => $month, 'label' => CarbonImmutable::parse($month.'-01')->format('F Y')],
                $this->statements->months($request->user()->affiliateOwner()),
            ),
        ]);
    }

    public function show(Request $request, string $month, string $format): Response
    {
        return $this->statements->download($request->user()->affiliateOwner(), $month, $format);
    }
}
