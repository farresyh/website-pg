<?php

namespace App\Services\PartnerApplication;

use App\Models\AffiliateUser;
use App\Models\PartnerApplication;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\WalletTopupAttempt;
use App\Services\PartnerApplication\PartnerApplicationStatus as Status;
use App\Services\Reseller\ResellerProvisioningService;
use App\Services\Reseller\ResellerTierChangeService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-133 decisions 2–11 and the 2026-12-23 addendum: every status change of a reseller
 * application, each under a row lock, so a double click or two admins cannot move one application
 * twice. Pay provisions the reseller through `ResellerProvisioningService`, and `reseller_id` is
 * unique, so an application can never make a second account.
 *
 *   email_pending ─verify→ invited ─Pay→ awaiting_payment ─first paid top-up→ approved
 *   Invite directly ──────────↗     email_pending / invited ─decline→ declined
 *
 * The activation is `SelfServeActivation`; an unpaid account is closed by `ResellerClosureService`.
 */
final class PartnerApplicationService
{
    public const VERIFY_HOURS = 24;

    public const STAGE_TWO_DAYS = 14;

    public function __construct(
        private readonly PartnerApplicationMailer $mailer,
        private readonly PartnerApplicationDocuments $documents,
        private readonly ResellerProvisioningService $provisioning,
        private readonly ResellerTierChangeService $tierChanges,
    ) {}

    /**
     * Stage 1 from the public form. Sending the form again while the email is still unconfirmed
     * refreshes that application and sends a new link (a lost email is the usual reason).
     *
     * @param  array<string, mixed>  $answers  validated stage-1 fields, consent given
     */
    public function submitStageOne(array $answers): void
    {
        $email = self::normaliseEmail($answers['email']);

        DB::transaction(function () use ($answers, $email) {
            $this->refuseKnownEmail($email);

            $open = PartnerApplication::query()->where('active_email', $email)->lockForUpdate()->first();
            if ($open !== null && $open->status !== Status::EmailPending) {
                throw self::emailInUse();
            }

            $token = Str::random(64);
            $application = $open ?? new PartnerApplication(['source' => 'public']);
            $application->fill([
                ...self::stageOneFields($answers),
                'self_serve' => true,
                'password' => $answers['password'],
                'status' => Status::EmailPending,
                'email' => $email,
                'active_email' => $email,
                'stage1_notice_version' => PartnerApplicationNotice::VERSION,
                'stage1_consented_at' => now(),
                ...self::tokenFields($token, now()->addHours(self::VERIFY_HOURS)),
            ])->save();

            $this->mailer->verifyEmail($application, $token);
        });
    }

    /** The email link: null for a dead link, else the new stage-two token, so the page goes straight to the details. */
    public function verifyEmail(string $token): ?string
    {
        return DB::transaction(function () use ($token) {
            $application = $this->lockByToken($token, Status::EmailPending);
            if ($application === null) {
                return null;
            }

            // Decision 1: no screening; the confirmed applicant goes straight to the documents.
            $stageTwo = Str::random(64);
            $application->update(['status' => Status::Invited, 'email_verified_at' => now(), ...self::tokenFields($stageTwo, now()->addDays(self::STAGE_TWO_DAYS))]);
            $this->mailer->stageTwoLink($application, $stageTwo);

            return $stageTwo;
        });
    }

    /**
     * Invite directly (decision 6): someone the founder knows skips stage 1's screening. The admin
     * vouches for the email, so it counts as verified; the stage-2 link goes to it at once.
     *
     * @param  array<string, mixed>  $answers
     */
    public function inviteDirectly(array $answers, int $adminId): PartnerApplication
    {
        $email = self::normaliseEmail($answers['email']);

        return DB::transaction(function () use ($answers, $email, $adminId) {
            $this->refuseKnownEmail($email);
            if (PartnerApplication::query()->where('active_email', $email)->lockForUpdate()->exists()) {
                throw self::emailInUse();
            }

            $token = Str::random(64);
            $application = PartnerApplication::query()->create([
                ...self::stageOneFields($answers),
                'source' => 'admin',
                // Decision 11: Invite directly feeds the self-serve flow (documents, then Pay).
                'self_serve' => true,
                'status' => Status::Invited,
                'email' => $email,
                'active_email' => $email,
                'email_verified_at' => now(),
                'decided_by_admin_id' => $adminId,
                ...self::tokenFields($token, now()->addDays(self::STAGE_TWO_DAYS)),
            ]);

            $this->mailer->stageTwoLink($application, $token);

            return $application;
        });
    }

    /** The admin's "Send a new link" for an `invited` application: the old token stops working. */
    public function sendStageTwoLink(PartnerApplication $application): PartnerApplication
    {
        return $this->transition($application, [Status::Invited], function (PartnerApplication $locked) {
            $token = Str::random(64);
            $locked->update(self::tokenFields($token, now()->addDays(self::STAGE_TWO_DAYS)));
            $this->mailer->stageTwoLink($locked, $token);
        });
    }

    /**
     * Decision 13: the portal login's answer for an unpaid self-serve applicant: a fresh onboarding
     * link token (the previous one stops working) and the step to land on. Null when this email has
     * no such application or the password is not its password.
     *
     * @return array{onboarding_token: string, step: string}|null
     */
    public function signInToOnboarding(string $email, string $password): ?array
    {
        return DB::transaction(function () use ($email, $password) {
            $application = $this->lockUnpaidSelfServe($email);
            if ($application === null || $application->password === null || ! Hash::check($password, $application->password)) {
                return null;
            }

            $token = Str::random(64);
            $application->update(self::tokenFields($token, now()->addDays(self::STAGE_TWO_DAYS)));

            return ['onboarding_token' => $token, 'step' => $this->step($application)];
        });
    }

    /** Decision 3: "forgot password" before payment emails a fresh onboarding link. False when there is no unpaid self-serve application. */
    public function sendOnboardingLink(string $email): bool
    {
        return DB::transaction(function () use ($email) {
            $application = $this->lockUnpaidSelfServe($email);
            if ($application === null) {
                return false;
            }

            $token = Str::random(64);
            $application->update(self::tokenFields($token, now()->addDays(self::STAGE_TWO_DAYS)));
            $this->mailer->stageTwoLink($application, $token);

            return true;
        });
    }

    /** Decision 3: a new password from the onboarding link, for an unpaid self-serve application. */
    public function setOnboardingPassword(PartnerApplication $application, string $password): PartnerApplication
    {
        return $this->transition($application, [Status::Invited, Status::AwaitingPayment], function (PartnerApplication $locked) use ($password) {
            $locked->update(['password' => $password]);
        });
    }

    /** Where the applicant is (decision 13), computed from what is stored: documents, pay or payment_pending. */
    public function step(PartnerApplication $application): string
    {
        if ($application->status === Status::AwaitingPayment) {
            $pending = WalletTopupAttempt::query()->where('reseller_id', $application->reseller_id)
                ->where('status', WalletTopupAttemptStatus::Pending->value)->where('expires_at', '>', now())->exists();

            return $pending ? 'payment_pending' : 'pay';
        }

        try {
            $this->assertStageTwoComplete($application);
        } catch (ValidationException) {
            return 'documents';
        }

        return 'pay';
    }

    private function lockUnpaidSelfServe(string $email): ?PartnerApplication
    {
        return PartnerApplication::query()
            ->where('active_email', self::normaliseEmail($email))
            ->whereIn('status', [Status::Invited, Status::AwaitingPayment])
            ->lockForUpdate()
            ->first();
    }

    /** The stage-2 application behind a live link, or null (unknown, used, expired or revoked). */
    public function findByStageTwoToken(string $token): ?PartnerApplication
    {
        return PartnerApplication::query()
            ->where('token_hash', self::hash($token))
            ->whereIn('status', [Status::Invited, Status::AwaitingPayment])
            ->where('token_expires_at', '>', now())
            ->first();
    }

    /**
     * Save and resume (decision 7): stage-2 answers may be saved any number of times until submit.
     *
     * @param  array{owner_address?: ?string, business_address?: ?string, tax_number?: ?string}  $answers
     */
    public function saveStageTwo(PartnerApplication $application, array $answers): PartnerApplication
    {
        return $this->transition($application, [Status::Invited], function (PartnerApplication $locked) use ($answers) {
            $locked->update(array_intersect_key($answers, array_flip(['owner_address', 'business_address', 'tax_number'])));
        });
    }

    /**
     * ADR-133 2026-12-23 addendum, decisions 6 and 8: the self-serve Pay. The first press submits
     * the documents and provisions the reseller with the chosen tier (no invite yet; the link stays
     * live so the applicant can come back to pay); a later press before any payment switches the
     * tier at once. The caller then starts the first top-up for the returned reseller.
     */
    public function submitForPayment(PartnerApplication $application, int $tierId): Reseller
    {
        $reseller = null;

        $this->transition($application, [Status::Invited, Status::AwaitingPayment], function (PartnerApplication $locked) use ($tierId, &$reseller) {
            $tier = ResellerTier::query()->whereKey($tierId)->where('is_active', true)->whereNotNull('self_serve_first_topup_sen')->first();
            if ($tier === null) {
                throw ValidationException::withMessages(['reseller_tier_id' => ['Choose one of the tiers offered.']]);
            }

            if ($locked->status === Status::AwaitingPayment) {
                $reseller = $locked->reseller;
                if (WalletTopupAttempt::query()->where('reseller_id', $reseller->id)->where('status', WalletTopupAttemptStatus::Paid->value)->exists()) {
                    throw ValidationException::withMessages(['status' => ['Your first payment is in. Sign in to the portal.']]);
                }
                $this->tierChanges->setFirstTier($reseller, $tier->id);

                return;
            }

            $this->assertStageTwoComplete($locked);
            if (AffiliateUser::query()->whereRaw('LOWER(email) = ?', [$locked->email])->exists()) {
                throw self::emailInUse();
            }

            $reseller = $this->provisioning->provision([
                'business_name' => $locked->business_name ?: $locked->owner_name,
                'contact_name' => $locked->owner_name,
                'email' => $locked->email,
                'phone' => $locked->phone,
                'reseller_tier_id' => $tier->id,
            ], sendInvite: false);

            $locked->update(['status' => Status::AwaitingPayment, 'reseller_id' => $reseller->id, ...self::stageTwoSubmitted()]);
        });

        return $reseller->fresh();
    }

    private function assertStageTwoComplete(PartnerApplication $application): void
    {
        $errors = [];
        if (blank($application->owner_address)) {
            $errors['owner_address'] = ['Enter your address.'];
        }
        if ($application->isCompany() && blank($application->business_address)) {
            $errors['business_address'] = ['Enter your business address.'];
        }
        foreach ($this->documents->missingKinds($application) as $kind) {
            $errors['documents.'.$kind] = ['This document is required.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, mixed> */
    private static function stageTwoSubmitted(): array
    {
        return ['stage2_notice_version' => PartnerApplicationNotice::VERSION, 'stage2_consented_at' => now(), 'submitted_at' => now()];
    }

    /** One short email, no reasons, sent once (decision 6). Data is deleted 90 days later. */
    public function decline(PartnerApplication $application, int $adminId): PartnerApplication
    {
        return $this->transition($application, [Status::EmailPending, Status::Invited], function (PartnerApplication $locked) use ($adminId) {
            $verified = $locked->email_verified_at !== null;
            $locked->update([
                'status' => Status::Declined,
                'active_email' => null,
                'token_hash' => null,
                'token_expires_at' => null,
                'decided_at' => now(),
                'decided_by_admin_id' => $adminId,
            ]);
            // An unconfirmed email may not be the applicant's: nothing is sent to it.
            if ($verified) {
                $this->mailer->declined($locked);
            }
        });
    }

    /**
     * 2026-12-23 addendum, decision 9: the founder has read a self-serve account's documents, so its
     * reseller may now issue API keys. Once only; a bad document is answered with Close account.
     */
    public function markDocumentsReviewed(PartnerApplication $application, int $adminId): PartnerApplication
    {
        return $this->transition($application, [Status::AwaitingPayment, Status::Approved], function (PartnerApplication $locked) use ($adminId) {
            if (! $locked->self_serve) {
                throw ValidationException::withMessages(['status' => ['Only a self-serve application is reviewed this way; this one was approved by hand.']]);
            }
            if ($locked->documents_reviewed_at === null) {
                $locked->update(['documents_reviewed_at' => now(), 'documents_reviewed_by_admin_id' => $adminId]);
            }
        });
    }

    /**
     * Delete applicant data (a data-subject request, and the retention command): the files, then
     * the row. A reseller made from it stays; it just shows "KYC outside the system" afterwards.
     */
    public function deleteData(PartnerApplication $application): void
    {
        DB::transaction(function () use ($application) {
            $locked = PartnerApplication::query()->lockForUpdate()->find($application->id);
            if ($locked === null) {
                return;
            }
            $this->documents->deleteAllFor($locked);
            $locked->delete();
        });
    }

    /**
     * @param  list<Status>  $from
     * @param  callable(PartnerApplication): void  $change
     */
    private function transition(PartnerApplication $application, array $from, callable $change): PartnerApplication
    {
        return DB::transaction(function () use ($application, $from, $change) {
            $locked = PartnerApplication::query()->lockForUpdate()->findOrFail($application->id);
            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['status' => ['This application has moved on; refresh and try again.']]);
            }
            $change($locked);

            return $locked->fresh();
        });
    }

    private function lockByToken(string $token, Status $status): ?PartnerApplication
    {
        return PartnerApplication::query()
            ->where('token_hash', self::hash($token))
            ->where('status', $status)
            ->where('token_expires_at', '>', now())
            ->lockForUpdate()
            ->first();
    }

    /** Decision 5: an email that is any portal login, open or closed, cannot apply. */
    private function refuseKnownEmail(string $email): void
    {
        if (AffiliateUser::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw self::emailInUse();
        }
    }

    private static function emailInUse(): ValidationException
    {
        return ValidationException::withMessages(['email' => ['We cannot take an application for this email. Please contact us at '.config('services.onboarding.privacy_contact').'.']]);
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private static function stageOneFields(array $answers): array
    {
        return array_intersect_key($answers, array_flip([
            'applicant_type', 'owner_name', 'business_name', 'phone',
        ]));
    }

    /** @return array{token_hash: string, token_expires_at: \DateTimeInterface} */
    private static function tokenFields(string $token, \DateTimeInterface $expires): array
    {
        return ['token_hash' => self::hash($token), 'token_expires_at' => $expires];
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function normaliseEmail(string $email): string
    {
        return Str::lower(trim($email));
    }
}
