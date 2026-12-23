<?php

namespace App\Services\Clip;

use App\Models\ClipperPlatformAccount;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Clip\Platform\PlatformTokenStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 2026-12-23 addendum, Y4 (fixes T4): every connected account's access is proven at
 * least daily. An account not proven in the last 24 hours (connect, refresh, or a call with its
 * token) has its token refreshed. A grant the platform says is gone is disconnected through
 * ClipperPlatformAccountService::disconnect(), the one deletion path (tokens, name, picture,
 * snapshots and video IDs at once; payout records stay; tracking clips become Final). Any other
 * refusal or an outage changes nothing. Covers YouTube's §III.E.4 (30 days) and §III.D.2.3 (7 days).
 *
 * The fuse: `invalid_grant` also means "issued to another client", so a swapped client key makes
 * every account look gone. Above MAX_DISCONNECTS_PER_RUN gone grants in one run, nothing is
 * disconnected and the founder is alerted (once a day); the next run tries again.
 */
final class ClipPlatformAccessCheck
{
    // ponytail: a fixed count, not a share of accounts; make it a share once clippers number in the hundreds.
    public const MAX_DISCONNECTS_PER_RUN = 5;

    public function __construct(
        private readonly PlatformTokenStore $tokens,
        private readonly ClipperPlatformAccountService $accounts,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** @return array{checked: int, gone: int, failed: int, held: bool} */
    public function run(): array
    {
        $result = ['checked' => 0, 'gone' => 0, 'failed' => 0, 'held' => false];
        $gone = [];
        ClipperPlatformAccount::query()->connected()->whereNotNull('refresh_token')
            ->where(fn ($q) => $q->whereNull('access_checked_at')->orWhere('access_checked_at', '<=', now()->subDay()))
            ->orderBy('id')->each(function (ClipperPlatformAccount $account) use (&$result, &$gone) {
                $outcome = $this->tokens->check($account);
                match ($outcome) {
                    'ok' => $result['checked']++,
                    'gone' => $gone[] = $account,
                    'failed' => $result['failed']++,
                    'skipped' => null,
                };
            });
        $result['gone'] = count($gone);

        if (count($gone) > self::MAX_DISCONNECTS_PER_RUN) {
            $result['held'] = true;
            Log::error('Clip platform access check held its disconnects', ['gone' => count($gone)]);
            if (Cache::add('clip-access-check-held:'.now()->toDateString(), true, now()->addDay())) {
                $this->alerter->alert(
                    'PekanClip: '.count($gone).' platform accounts look revoked at once; none was disconnected',
                    'The daily access check found more than '.self::MAX_DISCONNECTS_PER_RUN." accounts whose platform answered invalid_grant in one run. That is most likely our own client key or secret (a key swap answers invalid_grant for every old token), not clippers revoking.\n\nCheck the platform's credentials on the server. Nothing is deleted while this holds; each run tries again.",
                    'PekanClip',
                );
            }

            return $result;
        }
        foreach ($gone as $account) {
            $this->accounts->disconnect($account);
        }

        return $result;
    }
}
