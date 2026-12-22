<?php

namespace App\Services\PartnerApplication;

use App\Models\PartnerApplication;
use App\Models\ResellerTier;
use App\Models\WalletTopupAttempt;
use App\Services\Reseller\ResellerWalletTopupService;

/**
 * ADR-133 2026-12-23 addendum, decisions 5–7: the self-serve Pay. The application step provisions
 * (or re-tiers) the reseller under the application's lock; the first top-up then starts through the
 * one top-up seam, at the tier's fixed amount, computed here and never taken from the client. The
 * gateway call runs outside the application lock, as every top-up's does.
 */
final class SelfServeSignupService
{
    public function __construct(
        private readonly PartnerApplicationService $applications,
        private readonly ResellerWalletTopupService $topups,
    ) {}

    /** @param  array<string, mixed>  $channelProperties */
    public function startPayment(PartnerApplication $application, int $tierId, string $channelCode, array $channelProperties): WalletTopupAttempt
    {
        $reseller = $this->applications->submitForPayment($application, $tierId);
        $tier = ResellerTier::query()->findOrFail($tierId);

        return $this->topups->initiate($reseller, (int) $tier->self_serve_first_topup_sen, $channelCode, $channelProperties, firstTier: $tier);
    }
}
