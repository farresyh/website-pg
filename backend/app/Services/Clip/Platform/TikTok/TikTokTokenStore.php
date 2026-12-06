<?php

namespace App\Services\Clip\Platform\TikTok;

use App\Models\ClipperPlatformAccount;
use App\Services\Clip\Platform\ClipAccountNeedsReconnect;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformTokens;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 PR 7 (M3): a connected TikTok account's access token, refreshed when needed.
 *
 * TikTok rotates the refresh token on every refresh, and a replaced one fails later. Two workers
 * refreshing at once (the 12-hour check and a submission) would spend the same refresh token and
 * disconnect the clipper for nothing. So a refresh holds a per-account cache lock (Redis on
 * production), re-reads the row after taking it (another worker may have refreshed already), and
 * stores the new pair at once. No database row lock is held across the HTTP call.
 *
 * The one writer of an account's tokens after connect; connect and disconnect go through
 * ClipperPlatformAccountService.
 */
final class TikTokTokenStore
{
    /** Refresh a little before TikTok's expiry rather than fail a call on it. */
    private const EARLY_SECONDS = 300;

    public function __construct(private readonly TikTokApi $api) {}

    /**
     * @param  string|null  $rejected  an access token TikTok just refused: refresh unless another
     *                                 worker has already replaced it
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

        try {
            return Cache::lock("clip-tiktok-refresh:{$account->id}", 30)->block(15, function () use ($account, $rejected) {
                $account->refresh();
                $this->assertUsable($account);
                $replaced = $rejected !== null && $account->access_token !== $rejected;
                if (! $this->expiring($account) && ($rejected === null || $replaced)) {
                    return $account->access_token;
                }

                try {
                    $tokens = $this->api->refresh($account->refresh_token);
                } catch (TikTokRefused $e) {
                    $this->requireReauth($account, $e->getMessage());

                    throw new ClipAccountNeedsReconnect('TikTok refused the refresh token.');
                }
                $this->store($account, $tokens);

                return $tokens->accessToken;
            });
        } catch (LockTimeoutException) {
            throw new ClipPlatformUnavailable('Another TikTok token refresh is still running.');
        }
    }

    /**
     * Stores a refreshed pair under the account's row lock, the lock disconnect() takes: a
     * disconnect that committed while TikTok was answering wins, and the new token is revoked
     * rather than written back (security review 2026-12-06; Privacy §4: deleted at once).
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
            $this->api->revoke($tokens->accessToken);

            throw new ClipAccountNeedsReconnect('The TikTok account was disconnected during a token refresh.');
        }
        $account->refresh();
    }

    /** The account's clips pause and submissions on it ask for a reconnect (M3). */
    public function requireReauth(ClipperPlatformAccount $account, string $why): void
    {
        $account->forceFill(['reauth_required_at' => now()])->save();
        Log::warning('TikTok account needs reconnecting', ['account_id' => $account->id, 'why' => $why]);
    }

    private function assertUsable(ClipperPlatformAccount $account): void
    {
        if ($account->disconnected_at !== null || $account->reauth_required_at !== null || $account->access_token === null || $account->refresh_token === null) {
            throw new ClipAccountNeedsReconnect('The TikTok account must be reconnected.');
        }
    }

    private function expiring(ClipperPlatformAccount $account): bool
    {
        return $account->access_expires_at === null || $account->access_expires_at->lte(now()->addSeconds(self::EARLY_SECONDS));
    }
}
