<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clipper\UpdateClipperBankRequest;
use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\Withdrawal;
use App\Services\Clipper\ClipperBankDetailsService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Support\ContactMask;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-148 PR 6 (W3): a clipper's payout bank details and their payouts. The pages are PR 8's;
 * these endpoints are what they read and write. Only the clipper's own money, never a rate,
 * margin or anything about the campaign's KOL (T19).
 */
class ClipperPayoutController extends Controller
{
    public function __construct(private readonly ClipperPayoutService $payouts) {}

    public function show(Request $request): JsonResponse
    {
        $clipper = $this->clipper($request);
        $amounts = $this->payouts->amounts($clipper->id, CarbonImmutable::now()->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth());

        return response()->json([
            'balance_sen' => $amounts['balance_now'],
            'held_for_review_sen' => $amounts['reserve_now'],
            ...ClipperPayoutService::terms($clipper->bank_country),
            'bank' => $clipper->hasBankDetails() ? [
                'legal_name' => $clipper->legal_name,
                'bank_name' => $clipper->bank_name,
                'bank_account_no' => ContactMask::accountNo($clipper->bank_account_no),
                'bank_account_holder' => $clipper->bank_account_holder,
                'bank_country' => $clipper->bank_country,
                'swift_bic' => $clipper->swift_bic,
            ] : null,
            'payouts' => Withdrawal::query()
                ->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipper->id)
                ->orderByDesc('id')->limit(36)->get()
                ->map(fn (Withdrawal $w) => [
                    'id' => $w->id,
                    'payout_period' => $w->payout_period,
                    'amount_sen' => $w->amount,
                    'transfer_fee_sen' => $w->transfer_fee_sen,
                    'sent_sen' => $w->amount - $w->transfer_fee_sen,
                    'status' => $w->status->value,
                    'transferred_on' => $w->transferred_on?->format('Y-m-d'),
                    // G2: the bank this payout went to, masked (the withdrawal's snapshot).
                    'method' => ['bank_name' => $w->bank_name, 'bank_account_no' => ContactMask::accountNo($w->bank_account_no), 'bank_country' => $w->bank_country],
                ])->values(),
        ]);
    }

    public function updateBank(UpdateClipperBankRequest $request, ClipperBankDetailsService $bank): JsonResponse
    {
        /** @var AffiliateUser $user */
        $user = $request->user();
        $bank->change($this->clipper($request), $request->validated(), $user);

        return $this->show($request);
    }

    private function clipper(Request $request): Clipper
    {
        /** @var AffiliateUser $user */
        $user = $request->user();

        return Clipper::query()->findOrFail($user->owner_id);
    }
}
