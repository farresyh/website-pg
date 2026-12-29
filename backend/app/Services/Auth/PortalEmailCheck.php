<?php

namespace App\Services\Auth;

use App\Models\AffiliateUser;
use App\Models\PortalEmailCode;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Mail\MailSendException;
use App\Services\Mail\TransactionalMailer;
use App\Support\OneTimeCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

use function Illuminate\Support\defer;

/**
 * ADR-159 decisions 3 to 9: the emailed code a portal sign-in answers before it
 * spends balance, gives access or moves a payout, and the wait after a password reset. The only
 * writer of `email_code_at`, `fresh_code_at` and `actions_held_until`;
 * `RequirePortalEmailCode` puts it in front of a route.
 */
final class PortalEmailCheck
{
    private const MAX_SENDS_PER_HOUR = 5;

    /** How long an accepted code waits for the change it was asked for. */
    private const FRESH_MINUTES = 10;

    private const HOLD_HOURS = 24;

    public function __construct(
        private readonly TransactionalMailer $mailer,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** @return bool false when this login has had its codes for the hour */
    public function send(AffiliateUser $user, PersonalAccessToken $signIn): bool
    {
        // Per login, not per sign-in: a thief can open as many sign-ins as they like.
        return (bool) RateLimiter::attempt("portal-email-code:{$user->id}", self::MAX_SENDS_PER_HOUR, function () use ($user, $signIn) {
            $code = OneTimeCode::issue(PortalEmailCode::query(), self::ownedBy($signIn));

            $this->mailer->sendView($user->email, "{$code} is your PekanGame partner portal code", 'emails.portal-code', [
                'name' => $user->name,
                'code' => $code,
                'minutes' => OneTimeCode::EXPIRY_MINUTES,
                'isAffiliate' => $user->owner_type === AccountOwnerType::Affiliate,
            ]);

            return true;
        }, 3600);
    }

    public function verify(PersonalAccessToken $signIn, string $code): bool
    {
        if (! OneTimeCode::redeem(PortalEmailCode::query(), self::ownedBy($signIn), $code)) {
            return false;
        }

        $signIn->forceFill(['email_code_at' => $signIn->getAttribute('email_code_at') ?? now(), 'fresh_code_at' => now()])->save();

        return true;
    }

    /** Decision 3, ordering: has this sign-in ever answered a code? */
    public function answered(PersonalAccessToken $signIn): bool
    {
        return $signIn->getAttribute('email_code_at') !== null;
    }

    /** Decision 3, a key, webhook or bank account: take the unspent code; two calls at once cannot share it. */
    public function spend(PersonalAccessToken $signIn): bool
    {
        return PersonalAccessToken::query()
            ->whereKey($signIn->getKey())
            ->where('fresh_code_at', '>', now()->subMinutes(self::FRESH_MINUTES))
            ->update(['fresh_code_at' => null]) === 1;
    }

    /** Decision 5: the change was refused, so the code was not used up. */
    public function giveBack(PersonalAccessToken $signIn): void
    {
        PersonalAccessToken::query()->whereKey($signIn->getKey())->update(['fresh_code_at' => now()]);
    }

    public function heldUntil(AffiliateUser $user): ?Carbon
    {
        return $user->actions_held_until?->isFuture() ? $user->actions_held_until : null;
    }

    /** Decisions 8 and 9: a portal login whose existing password was just replaced. */
    public function holdAfterReset(AffiliateUser $user): void
    {
        $until = now()->addHours(self::HOLD_HOURS);
        $user->forceFill(['actions_held_until' => $until])->save();

        Log::warning('Portal password reset: actions held', ['affiliate_user_id' => $user->id, 'until' => $until->toIso8601String()]);

        // After the response: up to three emails, and none may fail the reset.
        defer(fn () => $this->tellOfReset($user, $until));
    }

    private function tellOfReset(AffiliateUser $user, Carbon $until): void
    {
        $isAffiliate = $user->owner_type === AccountOwnerType::Affiliate;
        $business = $user->ownerBusinessName() ?? ($isAffiliate ? 'An affiliate' : 'A reseller');

        foreach (array_unique(array_filter([$user->email, $user->resellerOwner()?->email, $user->affiliateOwner()?->email])) as $email) {
            try {
                $this->mailer->sendView($email, 'Your partner portal password was changed', 'emails.portal-password-changed', [
                    'business' => $business,
                    'isAffiliate' => $isAffiliate,
                    'until' => $until->copy()->timezone('Asia/Kuala_Lumpur')->format('j M Y, g:i A'),
                ]);
            } catch (MailSendException $e) {
                Log::error('Portal password notice not sent', ['affiliate_user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $this->alerter->alert(
            $isAffiliate ? 'Affiliate password reset' : 'Reseller password reset',
            "{$business} set a new portal password. ".($isAffiliate ? 'Changes to their payout bank details' : 'Portal orders, new API keys and webhook changes').' wait 24 hours. If they ask to end the wait, confirm on their registered WhatsApp number first.',
            'Security',
        );
    }

    public function releaseHold(AffiliateUser $user): void
    {
        $user->forceFill(['actions_held_until' => null])->save();
    }

    /** @return array{personal_access_token_id: int} */
    private static function ownedBy(PersonalAccessToken $signIn): array
    {
        return ['personal_access_token_id' => (int) $signIn->getKey()];
    }
}
