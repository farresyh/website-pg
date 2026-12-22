<?php

namespace App\Services\Reseller;

use App\Models\AffiliateUser;
use App\Models\Reseller;
use App\Services\Affiliate\AffiliateInviteService;
use App\Services\Auth\AccountOwnerType;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * ADR-133 decision 21: the one place a Reseller is created and given a portal login. Both admin
 * create paths call it today; the application approval (PR 3) calls it too, so there is never a
 * second copy of the steps below.
 */
final class ResellerProvisioningService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AffiliateInviteService $invites,
        private readonly ResellerTierChangeService $tierChanges,
    ) {}

    /**
     * The reseller, its wallet ledger account and its first portal login (the contact name and
     * email), with the set-password invite: all or nothing, so a failed invite leaves no account
     * behind. The tier is required: without one the account can neither order nor add balance.
     *
     * `$inviteAfterCommit` (ADR-133 decision 11, the application approval): the invite is sent once
     * the caller's transaction commits, and a mail failure is logged, never undoes the approval;
     * the admin's "Resend invite" covers it.
     *
     * `$sendInvite` false (ADR-133 2026-12-23 addendum, decision 6, the self-serve Pay): the login is
     * made without an invite; the first paid top-up sends it (`SelfServeActivation`).
     *
     * @param  array{business_name: string, contact_name: string, email: string, phone?: ?string, reseller_tier_id: ?int, notes?: ?string, internal_reason?: ?string}  $details
     */
    public function provision(array $details, bool $inviteAfterCommit = false, bool $sendInvite = true): Reseller
    {
        if (($details['reseller_tier_id'] ?? null) === null) {
            throw new InvalidArgumentException('A reseller is provisioned with a tier.');
        }

        return DB::transaction(function () use ($details, $inviteAfterCommit, $sendInvite) {
            $reseller = $this->create($details);
            $this->addPortalUser($reseller, $details['contact_name'], $details['email'], $inviteAfterCommit, $sendInvite);

            return $reseller;
        });
    }

    /**
     * A portal login with no password yet, and its set-password invite. The invite is sent inside
     * the transaction on purpose: if the email provider fails, no half-made user is left behind.
     */
    public function addPortalUser(Reseller $reseller, string $name, string $email, bool $inviteAfterCommit = false, bool $sendInvite = true): AffiliateUser
    {
        return DB::transaction(function () use ($reseller, $name, $email, $inviteAfterCommit, $sendInvite) {
            $user = AffiliateUser::query()->create([
                'owner_type' => AccountOwnerType::Reseller->value,
                'owner_id' => $reseller->id,
                'name' => $name,
                'email' => $email,
                'password' => null,
                'is_active' => true,
            ]);

            if (! $sendInvite) {
                return $user;
            }

            if ($inviteAfterCommit) {
                DB::afterCommit(fn () => rescue(
                    fn () => $this->invites->sendInvite($user),
                    fn (Throwable $e) => Log::warning('Reseller invite failed after approval', ['affiliate_user_id' => $user->id, 'error' => $e->getMessage()]),
                    report: false,
                ));
            } else {
                $this->invites->sendInvite($user);
            }

            return $user;
        });
    }

    /**
     * ADR-073 decision 3: the wallet ledger account is opened at creation, not at the first
     * top-up, because `LedgerService::debit()` locks an existing row and would otherwise fail on
     * an account that was never opened. Runs inside provision()'s transaction.
     *
     * @param  array<string, mixed>  $details
     */
    private function create(array $details): Reseller
    {
        $reseller = Reseller::query()->create([
            'business_name' => $details['business_name'],
            'contact_name' => $details['contact_name'],
            'email' => $details['email'],
            'phone' => $details['phone'] ?? null,
            'reseller_tier_id' => $details['reseller_tier_id'],
            'notes' => $details['notes'] ?? null,
            'internal_reason' => $details['internal_reason'] ?? null,
        ]);

        $this->ledger->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);
        // ADR-139 decision 7: the first tier is history too, effective at once.
        $this->tierChanges->recordInitial($reseller);

        return $reseller;
    }
}
