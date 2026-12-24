<?php

namespace App\Services\Clip\Platform;

use App\Models\ClipperPlatformAccount;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 PR 7 (M3), Y11: a connected account's access token, refreshed when needed, for every
 * platform (only the refresh and revoke calls are the platform's, through ClipPlatformOAuth).
 *
 * TikTok rotates the refresh token on every refresh, and a replaced one fails later. Two workers
 * refreshing at once (the 12-hour check and a submission) would spend the same refresh token and
 * disconnect the clipper for nothing. So a refresh holds a per-account cache lock (Redis on
 * production), re-reads the row after taking it (another worker may have refreshed already), and
 * stores the new pair at once. No database row lock is held across the HTTP call. A platform that
 * returns no new refresh token (Google) keeps the stored one (PlatformTokens::columns()).
 *
 * The one writer of an account's tokens after connect; connect and disconnect go through
 * ClipperPlatformAccountService.
 */
final class PlatformTokenStore
{
    /** Refresh a little before the platform's expiry rather than fail a call on it. */
    private const EARLY_SECONDS = 300;

    public function __construct(
        private readonly ClipPlatformRegistry $platforms,
        private readonly PlatformGrantRevoker $grants,
    ) {}

    /**
     * M2: one call with the account's token. A refused token is retried once with a refreshed one;
     * refused again, the account needs a reconnect and this throws, so a token problem never looks
     * like an empty answer. A call the platform answered proves the access (Y4).
     *
     * @template T
     *
     * @param  callable(string): T  $call
     * @return T
     *
     * @throws ClipAccountNeedsReconnect
     * @throws ClipPlatformUnavailable
     */
    public function withToken(ClipperPlatformAccount $account, callable $call): mixed
    {
        $token = $this->accessToken($account);
        try {
            $answer = $call($token);
        } catch (ClipPlatformRefused) {
            try {
                $answer = $call($this->accessToken($account, rejected: $token));
            } catch (ClipPlatformRefused $e) {
                $this->requireReauth($account, $e->getMessage());

                throw new ClipAccountNeedsReconnect("{$account->platform} refused a fresh access token.");
            }
        }
        $this->markChecked($account);

        return $answer;
    }

    /**
     * @param  string|null  $rejected  an access token the platform just refused: refresh unless
     *                                 another worker has already replaced it
     *
     * @throws ClipAccountNeedsReconnect
     * @throws ClipPlatformUnavailable
     */
    public function accessToken(ClipperPlatformAccount $account, ?string $rejected = null): string
    {
        $account->refresh();
        $this->assertUsable($account);
        if ($rejected === null && ! $this->expiring($account)) {
            return $account->access_token;
        }
        $oauth = $this->platforms->oauth($account->platform)
            ?? throw new ClipPlatformUnavailable("No OAuth provider for {$account->platform}.");

        try {
            // The key keeps its pre-Y11 name for TikTok (`clip-tiktok-refresh:{id}`).
            return Cache::lock("clip-{$account->platform}-refresh:{$account->id}", 30)->block(15, function () use ($account, $rejected, $oauth) {
                $account->refresh();
                $this->assertUsable($account);
                $replaced = $rejected !== null && $account->access_token !== $rejected;
                if (! $this->expiring($account) && ($rejected === null || $replaced)) {
                    return $account->access_token;
                }

                try {
                    $tokens = $oauth->refresh($account->refresh_token);
                } catch (ClipPlatformRefused $e) {
                    $this->requireReauth($account, $e->getMessage());

                    throw new ClipAccountNeedsReconnect("{$account->platform} refused the refresh token.");
                }
                $this->store($account, $tokens);

                return $tokens->accessToken;
            });
        } catch (LockTimeoutException) {
            throw new ClipPlatformUnavailable("Another {$account->platform} token refresh is still running.");
        }
    }

    /**
     * Y4: proves the account's access by refreshing its token, under the same lock as a refresh.
     * A flagged account is tried too (a success clears the flag). Never deletes anything itself:
     * the caller decides what a `gone` means (ClipPlatformAccessCheck's fuse).
     *
     * @return 'ok'|'gone'|'failed'|'skipped' gone: the platform says the grant is gone (`invalid_grant`)
     */
    public function check(ClipperPlatformAccount $account): string
    {
        $oauth = $this->platforms->oauth($account->platform);
        if ($oauth === null) {
            return 'skipped';
        }

        try {
            return Cache::lock("clip-{$account->platform}-refresh:{$account->id}", 30)->block(15, function () use ($account, $oauth) {
                $account->refresh();
                if ($account->disconnected_at !== null || $account->refresh_token === null) {
                    return 'skipped';
                }
                try {
                    $tokens = $oauth->refresh($account->refresh_token);
                } catch (ClipPlatformRefused $e) {
                    Log::warning('Clip platform access check refused', ['account_id' => $account->id, 'platform' => $account->platform, 'gone' => $e->accessGone, 'why' => $e->getMessage()]);

                    return $e->accessGone ? 'gone' : 'failed';
                } catch (ClipPlatformUnavailable) {
                    return 'failed';
                }
                try {
                    $this->store($account, $tokens);
                } catch (ClipAccountNeedsReconnect) {
                    return 'skipped'; // disconnected while the platform answered
                }

                return 'ok';
            });
        } catch (LockTimeoutException) {
            return 'failed';
        }
    }

    /** Y4: a call the platform answered with the account's token proves the access too. */
    private function markChecked(ClipperPlatformAccount $account): void
    {
        ClipperPlatformAccount::query()->whereKey($account->id)->whereNull('disconnected_at')->update(['access_checked_at' => now()]);
    }

    /**
     * Stores a refreshed pair under the account's row lock, the lock disconnect() takes: a
     * disconnect that committed while the platform was answering wins, and the new token is
     * revoked rather than written back (security review 2026-12-06; Privacy §4: deleted at once).
     */
    private function store(ClipperPlatformAccount $account, PlatformTokens $tokens): void
    {
        $stored = DB::transaction(function () use ($account, $tokens) {
            $locked = ClipperPlatformAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($locked->disconnected_at !== null) {
                return false;
            }
            $locked->forceFill($tokens->columns())->save();

            return true;
        });

        if (! $stored) {
            $this->grants->revoke($account->clipper_id, $account->platform, $tokens->accessToken, $tokens->refreshToken);

            throw new ClipAccountNeedsReconnect("The {$account->platform} account was disconnected during a token refresh.");
        }
        $account->refresh();
    }

    /** The account's clips pause and submissions on it ask for a reconnect (M3). */
    public function requireReauth(ClipperPlatformAccount $account, string $why): void
    {
        $account->forceFill(['reauth_required_at' => now()])->save();
        Log::warning('Clip platform account needs reconnecting', ['account_id' => $account->id, 'platform' => $account->platform, 'why' => $why]);
    }

    private function assertUsable(ClipperPlatformAccount $account): void
    {
        if ($account->disconnected_at !== null || $account->reauth_required_at !== null || $account->access_token === null || $account->refresh_token === null) {
            throw new ClipAccountNeedsReconnect("The {$account->platform} account must be reconnected.");
        }
    }

    private function expiring(ClipperPlatformAccount $account): bool
    {
        return $account->access_expires_at === null || $account->access_expires_at->lte(now()->addSeconds(self::EARLY_SECONDS));
    }
}
