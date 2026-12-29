<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Http\Requests\Affiliate\UpdateAffiliateBankRequest;
use App\Http\Requests\Affiliate\UpdateAffiliateProfileRequest;
use App\Services\Affiliate\AffiliateBankDetailsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-059 59c: the affiliate Profile screen. Company identity
 * (`business_name`, `email`) is admin-controlled and read-only here;
 * the affiliate edits its contact details and its payout bank details, which
 * every monthly payout ticket copies.
 */
class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $affiliate = $request->user()->affiliateOwner();

        return response()->json([
            'business_name' => $affiliate->business_name,
            'contact_name' => $affiliate->contact_name,
            'email' => $affiliate->email,
            'phone' => $affiliate->phone,
            'bank_name' => $affiliate->bank_name,
            'bank_account_no' => $affiliate->bank_account_no,
            'bank_account_holder' => $affiliate->bank_account_holder,
            'writable' => $affiliate->isActive(),
        ]);
    }

    /** Refused for a deactivated affiliate by `affiliate.writable`, like the bank details below. */
    public function update(UpdateAffiliateProfileRequest $request): JsonResponse
    {
        $request->user()->affiliateOwner()->update($request->safe()->only(['contact_name', 'phone']));

        return $this->show($request);
    }

    /**
     * Behind an emailed code of its own (ADR-159 2026-12-29 addendum). Saved by
     * the one writer, which records and announces the change (ADR-058
     * 2026-11-16 addendum).
     */
    public function updateBank(UpdateAffiliateBankRequest $request, AffiliateBankDetailsService $bank): JsonResponse
    {
        $user = $request->user();
        $bank->change($user->affiliateOwner(), $request->validated(), $user, $user->currentAccessToken()?->getKey());

        return $this->show($request);
    }
}
