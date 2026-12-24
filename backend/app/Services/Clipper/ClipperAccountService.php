<?php

namespace App\Services\Clipper;

use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\ClipperTermsAcceptance;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipRefused;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Mail\TransactionalMailer;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Auth\PasswordBrokerFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-148 PR 1 (2026-12-01 addendum S2–S6): the one writer of clipper accounts.
 *
 * Sign-up takes no password. The emailed set-password link (the `affiliate_users` broker, 24
 * hours, single use, as a partner invite) proves the mailbox and sets the password in one step,
 * which is what marks the email verified. So nobody can pre-register someone else's email with a
 * password of their own and wait for the owner to verify it.
 */
final class ClipperAccountService
{
    public function __construct(
        private readonly PasswordBrokerFactory $brokers,
        private readonly TransactionalMailer $mailer,
        private readonly LedgerService $ledger,
        private readonly ClipperPlatformAccountService $platformAccounts,
    ) {}

    /**
     * S4: every outcome the caller can't distinguish. A partner's email, a verified clipper's
     * email, or a pending one all answer the same; only a pending clipper gets a mail (the link
     * again, the broker's 60-second throttle applies). The pending profile is never changed.
     *
     * ADR-148 PR 7 (M7): with `$verifiedEmail` (Google has proven the mailbox), the account is
     * verified at once and no link is mailed; the new login is returned so the caller can sign it
     * in. An email already in use still answers like any other (null).
     *
     * @param  array{display_name: string, email?: string, phone: string, phone_country?: ?string, country: string, language: string, date_of_birth: string}  $data
     */
    public function register(array $data, ?string $ip, ?string $verifiedEmail = null): ?AffiliateUser
    {
        $email = Str::lower(trim($verifiedEmail ?? $data['email']));
        $existing = AffiliateUser::query()->where('email', $email)->first();

        if ($existing !== null) {
            if ($verifiedEmail !== null) {
                Log::info('Clipper Google sign-up for an email already in use', ['affiliate_user_id' => $existing->id]);

                return null;
            }
            $clipper = $existing->clipperOwner();
            if ($clipper !== null && $clipper->email_verified_at === null && $clipper->isActive()) {
                $this->sendLink($existing, $clipper);
            }
            Log::info('Clipper sign-up for an email already in use', ['affiliate_user_id' => $existing->id]);

            return null;
        }

        $phone = PhoneNumber::canonical($data['phone'], $data['phone_country'] ?? $data['country']);
        if (Clipper::query()->where('phone_normalized', $phone)->exists()) {
            throw self::phoneTaken();
        }

        try {
            [$user, $clipper] = DB::transaction(function () use ($data, $email, $phone, $ip, $verifiedEmail) {
                $clipper = Clipper::query()->create([
                    'display_name' => trim($data['display_name']),
                    'country' => Str::upper($data['country']),
                    'language' => $data['language'],
                    'phone' => $data['phone'],
                    'phone_normalized' => $phone,
                    'date_of_birth' => $data['date_of_birth'],
                    'cross_border_consent_at' => now(),
                ]);
                if ($verifiedEmail !== null) {
                    $clipper->forceFill(['email_verified_at' => now()])->save();
                }
                $user = AffiliateUser::query()->create([
                    'owner_type' => AccountOwnerType::Clipper,
                    'owner_id' => $clipper->id,
                    'name' => $clipper->display_name,
                    'email' => $email,
                    'password' => null,
                    'is_active' => true,
                ]);
                ClipperTermsAcceptance::query()->create([
                    'clipper_id' => $clipper->id,
                    'terms_version' => ClipperTerms::VERSION,
                    'ip' => $ip,
                    'accepted_at' => now(),
                ]);
                // ADR-148 decision 35: the clipper's earnings account, the lock row reversals take (T1).
                $this->ledger->openAccount(LedgerOwnerType::Clipper, $clipper->id);

                return [$user, $clipper];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two sign-ups racing: the email loses silently (S4), the phone says so (S6).
            if (Clipper::query()->where('phone_normalized', $phone)->exists() && ! AffiliateUser::query()->where('email', $email)->exists()) {
                throw self::phoneTaken();
            }

            return null;
        }

        if ($verifiedEmail !== null) {
            return $user;
        }

        $this->sendLink($user, $clipper);

        return null;
    }

    /**
     * Set or reset the password from the emailed link. Clippers only: a partner's reset token is
     * refused here like a wrong one. The first success verifies the email; every success ends the
     * old sessions.
     */
    public function setPassword(string $email, string $token, string $password): void
    {
        $user = AffiliateUser::query()->where('email', Str::lower(trim($email)))->first();
        if ($user === null || $user->owner_type !== AccountOwnerType::Clipper) {
            throw ValidationException::withMessages(['email' => [__(Password::INVALID_TOKEN)]]);
        }

        $status = $this->brokers->broker('affiliate_users')->reset(
            ['email' => $user->email, 'token' => $token, 'password' => $password],
            function (AffiliateUser $user, string $password) {
                DB::transaction(function () use ($user, $password) {
                    $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
                    $clipper = $user->clipperOwner();
                    if ($clipper !== null && $clipper->email_verified_at === null) {
                        $clipper->forceFill(['email_verified_at' => now()])->save();
                    }
                    $user->tokens()->delete();
                });
            },
        );

        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }
    }

    /** Forgot password: an active clipper gets the link; anyone else gets nothing (the caller answers generically). */
    public function sendPasswordLink(string $email): string
    {
        $user = AffiliateUser::query()->where('email', Str::lower(trim($email)))->first();
        $clipper = $user?->clipperOwner();
        if ($clipper === null || ! $clipper->isActive() || ! $user->is_active) {
            return Password::INVALID_USER;
        }

        return $this->sendLink($user, $clipper);
    }

    /**
     * ADR-148 G4: the clipper edits their own name, phone, country and language. The phone stays
     * unique among clippers through PhoneNumber (S6); email and date of birth never change here.
     *
     * @param  array{display_name: string, phone: string, phone_country?: ?string, country: string, language: string}  $data
     */
    public function updateProfile(Clipper $clipper, array $data): Clipper
    {
        $phone = PhoneNumber::canonical($data['phone'], $data['phone_country'] ?? $data['country']);
        if (Clipper::query()->where('phone_normalized', $phone)->whereKeyNot($clipper->id)->exists()) {
            throw self::phoneTaken();
        }

        try {
            DB::transaction(function () use ($clipper, $data, $phone) {
                $clipper->forceFill([
                    'display_name' => trim($data['display_name']),
                    'phone' => $data['phone'],
                    'phone_normalized' => $phone,
                    'country' => Str::upper($data['country']),
                    'language' => $data['language'],
                ])->save();
                $clipper->login?->forceFill(['name' => $clipper->display_name])->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw self::phoneTaken();
        }

        return $clipper;
    }

    /** The set-password link's life (the `affiliate_users` broker's 24 hours). */
    public const PENDING_HOURS = 24;

    /**
     * Security review 2026-12-06: anyone can sign up with someone else's email and phone, so a
     * sign-up nobody verified holds them only while its link lives. After that it is discarded,
     * with its terms record, empty ledger account and reset token (nothing else can exist: an
     * unverified clipper cannot sign in). Also called when the mailbox owner signs in with
     * Google, who then signs up with their own answers (revises S2).
     */
    public function discardPending(Clipper $clipper): bool
    {
        return DB::transaction(function () use ($clipper) {
            $locked = Clipper::query()->lockForUpdate()->find($clipper->id);
            if ($locked === null || $locked->email_verified_at !== null) {
                return false;
            }
            $account = LedgerAccount::query()->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $locked->id);
            if (LedgerEntry::query()->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $locked->id)->exists()) {
                return false; // never happens for an unverified clipper; money is never deleted
            }
            $user = $locked->login;
            if ($user !== null) {
                DB::table('affiliate_password_reset_tokens')->where('email', $user->email)->delete();
                $user->tokens()->delete();
                $user->delete();
            }
            ClipperTermsAcceptance::query()->where('clipper_id', $locked->id)->delete();
            $account->delete();
            $locked->delete();

            return true;
        });
    }

    /** @return int how many expired, unverified sign-ups were discarded */
    public function discardExpiredPending(): int
    {
        return Clipper::query()->whereNull('email_verified_at')->where('created_at', '<', now()->subHours(self::PENDING_HOURS))
            ->get()->filter(fn (Clipper $c) => $this->discardPending($c))->count();
    }

    /** S5: suspension ends every session at once; EnsureAccountType and login refuse it from then. */
    public function suspend(Clipper $clipper, string $reason): void
    {
        DB::transaction(function () use ($clipper, $reason) {
            $clipper = $this->lockOpen($clipper);
            $clipper->forceFill(['status' => ClipperStatus::Suspended, 'status_reason' => $reason, 'status_changed_at' => now()])->save();
            $clipper->login?->tokens()->delete();
        });
    }

    /** Y10: a test clipper may use a platform before it opens to everyone. Its money is real and stays in the books. */
    public function markTest(Clipper $clipper, bool $isTest): void
    {
        $clipper->forceFill(['is_test' => $isTest])->save();
    }

    public function reactivate(Clipper $clipper): void
    {
        DB::transaction(function () use ($clipper) {
            $this->lockOpen($clipper)->forceFill(['status' => ClipperStatus::Active, 'status_reason' => null, 'status_changed_at' => now()])->save();
        });
    }

    /**
     * Terms §9, Privacy §4 and TikTok's grant: the clipper asked to close (by email; an admin
     * acts). Sessions end and the account is marked closed first, so nothing new can connect;
     * then every platform account goes through disconnect(), the one deletion path. Safe to run
     * again: a half-finished close (a failure between accounts) is finished by a second run.
     * The ledger, payout and fraud records stay (decision 43); the balance is still paid.
     */
    public function close(Clipper $clipper, string $reason): void
    {
        DB::transaction(function () use ($clipper, $reason) {
            $locked = Clipper::query()->lockForUpdate()->findOrFail($clipper->id);
            if ($locked->status !== ClipperStatus::Closed) {
                $locked->forceFill(['status' => ClipperStatus::Closed, 'status_reason' => $reason, 'status_changed_at' => now()])->save();
            }
            $locked->login?->tokens()->delete();
        });

        ClipperPlatformAccount::query()->where('clipper_id', $clipper->id)->whereNull('disconnected_at')->get()
            ->each(fn (ClipperPlatformAccount $account) => $this->platformAccounts->disconnect($account));
    }

    /** A closed account is never reopened or suspended over its closure. */
    private function lockOpen(Clipper $clipper): Clipper
    {
        $locked = Clipper::query()->lockForUpdate()->findOrFail($clipper->id);
        if ($locked->status === ClipperStatus::Closed) {
            throw new ClipRefused('closed', 'This account is closed.');
        }

        return $locked;
    }

    private function sendLink(AffiliateUser $user, Clipper $clipper): string
    {
        $welcome = $clipper->email_verified_at === null;

        return $this->brokers->broker('affiliate_users')->sendResetLink(
            ['email' => $user->email],
            fn (AffiliateUser $user, string $token) => $this->mailer->sendView(
                $user->email,
                ClipperMailCopy::subject($clipper->language, $welcome),
                'emails.clipper-set-password',
                [
                    'copy' => ClipperMailCopy::setPassword($clipper->language, $welcome),
                    'name' => $clipper->display_name,
                    'url' => self::setPasswordUrl($token, $user->email, $clipper->language),
                ],
            ),
        );
    }

    /** `lang` opens the page in the clipper's language (the site otherwise defaults to Malay). */
    public static function setPasswordUrl(string $token, string $email, string $language): string
    {
        return rtrim((string) config('services.clippers.url'), '/').'/set-password?'.http_build_query(['token' => $token, 'email' => $email, 'lang' => $language]);
    }

    private static function phoneTaken(): ValidationException
    {
        return ValidationException::withMessages(['phone' => ['This phone number is already registered.']]);
    }
}
