<?php

namespace App\Services\PartnerApplication;

use App\Models\AffiliateUser;
use App\Models\PartnerApplication;
use App\Models\Reseller;
use App\Models\WalletTopupAttempt;
use App\Services\Affiliate\AffiliateInviteService;
use App\Services\Auth\AccountOwnerType;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\PartnerApplication\PartnerApplicationStatus as Status;
use App\Services\Reseller\ResellerTierChangeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ADR-133 2026-12-23 addendum, decisions 6–8: a paid self-serve first top-up opens the account.
 * Called by `ResellerWalletService::completeTopup()` inside its transaction, after the credit, for
 * an attempt that carries `first_tier_id`. The application row is the once-only guard: only the
 * payment that moves it out of `awaiting_payment` sets the tier (the one it paid for); any other
 * first payment, late or concurrent, has already been credited and changes nothing else.
 */
final class SelfServeActivation
{
    public function __construct(
        private readonly ResellerTierChangeService $tierChanges,
        private readonly AffiliateInviteService $invites,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** Taken before the credit (lock order: attempt → application → reseller). */
    public function lockApplication(WalletTopupAttempt $attempt): ?PartnerApplication
    {
        return PartnerApplication::query()->where('reseller_id', $attempt->reseller_id)->lockForUpdate()->first();
    }

    public function onFirstTopupPaid(WalletTopupAttempt $paid): void
    {
        $application = $this->lockApplication($paid);
        if ($application === null || $application->status !== Status::AwaitingPayment) {
            Log::info('Self-serve first top-up paid on an account already open', ['wallet_topup_attempt_id' => $paid->id, 'reseller_id' => $paid->reseller_id]);

            return;
        }

        $reseller = Reseller::withTrashed()->findOrFail($paid->reseller_id);
        $this->tierChanges->setFirstTier($reseller, $paid->first_tier_id);
        $user = AffiliateUser::query()->where('owner_type', AccountOwnerType::Reseller->value)->where('owner_id', $reseller->id)->orderBy('id')->first();
        // Decision 3: the sign-up password becomes the portal login (already a hash, kept as is);
        // only an applicant without one (Invite directly) gets the set-password email.
        $passwordMoved = $user !== null && $application->password !== null;
        if ($passwordMoved) {
            $user->forceFill(['password' => $application->password])->save();
        }
        $application->update([
            'password' => null,
            'status' => Status::Approved,
            'active_email' => null,
            'token_hash' => null,
            'token_expires_at' => null,
            'decided_at' => now(),
        ]);

        $tierName = $reseller->fresh()->tier?->name ?? 'its tier';
        DB::afterCommit(function () use ($user, $passwordMoved, $reseller, $paid, $tierName) {
            if ($user !== null && ! $passwordMoved) {
                rescue(
                    fn () => $this->invites->sendInvite($user),
                    fn (Throwable $e) => Log::warning('Self-serve reseller invite failed after payment', ['affiliate_user_id' => $user->id, 'error' => $e->getMessage()]),
                    report: false,
                );
            }
            rescue(fn () => $this->alerter->alert(
                'New self-serve reseller',
                "{$reseller->business_name} paid its first top-up of RM".number_format($paid->amount_sen / 100, 2)." on {$tierName}. Review its documents in Admin → Partners → Applications.",
                'Partners',
            ), report: false);
        });
    }
}
