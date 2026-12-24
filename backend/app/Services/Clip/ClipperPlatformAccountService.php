<?php

namespace App\Services\Clip;

use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\ClipReview;
use App\Models\ClipSnapshot;
use App\Models\LedgerEntry;
use App\Models\Withdrawal;
use App\Services\Clip\Platform\PlatformGrantRevoker;
use App\Services\Clip\Platform\PlatformTokens;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-148 decision 20, S7: the one writer of a clipper's connected platform accounts.
 * One platform account belongs to one clipper, ever (the unique HMAC is the race guard);
 * a clipper connects up to three per platform. The connect flow (ClipperOAuthService, one for
 * every platform, Y11) calls connect() once the platform's OAuth has proven ownership.
 * Reconnecting the same account stores its new tokens and clears a reauth flag (PR 7, M3).
 */
final class ClipperPlatformAccountService
{
    public const MAX_PER_PLATFORM = 3;

    public function connect(Clipper $clipper, string $platform, string $externalId, ?string $displayName, ?string $avatarUrl, ?PlatformTokens $tokens = null): ClipperPlatformAccount
    {
        $hmac = ClipFingerprint::of($platform, $externalId);

        try {
            return DB::transaction(function () use ($clipper, $platform, $externalId, $displayName, $avatarUrl, $hmac, $tokens) {
                Clipper::query()->lockForUpdate()->findOrFail($clipper->id);

                $account = ClipperPlatformAccount::query()->where('platform', $platform)->where('account_hmac', $hmac)->first();
                if ($account !== null && $account->clipper_id !== $clipper->id) {
                    throw self::taken();
                }

                if ($account?->disconnected_at === null && $account !== null) {
                    $account->forceFill(['display_name' => $displayName, 'avatar_url' => $avatarUrl, ...($tokens?->columns() ?? [])])->save();

                    return $account;
                }

                $connected = ClipperPlatformAccount::query()->connected()->where('clipper_id', $clipper->id)->where('platform', $platform)->count();
                if ($connected >= self::MAX_PER_PLATFORM) {
                    throw new ClipRefused('account_limit', sprintf('You can connect up to %d accounts per platform.', self::MAX_PER_PLATFORM));
                }

                $account ??= (new ClipperPlatformAccount)->forceFill(['clipper_id' => $clipper->id, 'platform' => $platform, 'account_hmac' => $hmac]);
                $account->forceFill([
                    'display_name' => $displayName,
                    'avatar_url' => $avatarUrl,
                    'external_id' => $externalId,
                    'connected_at' => now(),
                    'disconnected_at' => null,
                    ...($tokens?->columns() ?? []),
                ])->save();

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw self::taken();
        }
    }

    /**
     * ADR-148 PR 7 (M1, M8, M9), 2026-11-26 decision 5, C7: the clipper disconnects an account.
     * - Its tracking clips become Final, paid on what they have earned. Left `tracking`, a later
     *   reconnect would read them as missing twice and reverse everything (M1).
     * - Tokens, the platform ID, name and picture go; so do its clips' snapshots and video IDs.
     *   Only a paid clip (M9) keeps its link and counted views, for its payout record (C7).
     * - Review screenshots of its clips go too (security review 2026-12-06: a capture of the
     *   clip's page is TikTok data); the review row itself (who, when, decision) stays. The
     *   files are deleted after commit, so a rollback never leaves a row pointing at nothing.
     * - The HMACs stay (S7, C11). The token is revoked at the platform after commit, best-effort.
     * - The account row is locked, as PlatformTokenStore locks it before storing a refresh: one of
     *   the two always sees the other, so a refreshed token is never left behind (or unrevoked).
     *
     * The one deletion path for a platform account's data: closing a clipper calls it per account.
     */
    public function disconnect(ClipperPlatformAccount $account): void
    {
        [$tokens, $screenshots] = DB::transaction(function () use ($account) {
            Clipper::query()->lockForUpdate()->findOrFail($account->clipper_id);
            $account = ClipperPlatformAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($account->disconnected_at !== null) {
                return [[null, null], []];
            }
            $tokens = [$account->access_token, $account->refresh_token];

            $clips = Clip::query()->where('clipper_platform_account_id', $account->id);
            $paid = $this->paidClipIds($account->clipper_id, (clone $clips)->pluck('id')->all());

            $reviews = ClipReview::query()->whereIn('clip_id', (clone $clips)->select('id'))->whereNotNull('screenshot_path');
            $screenshots = (clone $reviews)->pluck('screenshot_path')->all();
            (clone $reviews)->update(['screenshot_path' => null]);

            (clone $clips)->where('status', ClipStatus::Tracking->value)->update(['status' => ClipStatus::Final->value]);
            ClipSnapshot::query()->whereIn('clip_id', (clone $clips)->select('id'))->delete();
            (clone $clips)->update(['video_id' => null]);
            (clone $clips)->whereNotIn('id', $paid)->update(['video_url' => null, 'counted_views' => null]);

            $account->forceFill([
                'external_id' => null, 'display_name' => null, 'avatar_url' => null,
                'access_token' => null, 'access_expires_at' => null, 'refresh_token' => null, 'refresh_expires_at' => null,
                'scopes' => null, 'reauth_required_at' => null, 'access_checked_at' => null, 'disconnected_at' => now(),
            ])->save();

            return [$tokens, $screenshots];
        });

        if ($screenshots !== []) {
            Storage::disk(config('filesystems.accounting_disk'))->delete($screenshots);
        }
        $account->refresh();
        // T1 (Y11): revoked at the account's own platform, whichever it is.
        if ($tokens[0] !== null) {
            app(PlatformGrantRevoker::class)->revoke($account->clipper_id, $account->platform, ...$tokens);
        }
    }

    /**
     * M9: a clip is paid when it has a credit written before the cut-off of one of its clipper's
     * Completed payouts (S13: what a ticket pays is the balance at its cut-off).
     *
     * @param  list<int>  $clipIds
     * @return list<int>
     */
    private function paidClipIds(int $clipperId, array $clipIds): array
    {
        $period = Withdrawal::query()->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipperId)
            ->where('status', WithdrawalStatus::Completed->value)->max('payout_period');
        if ($period === null || $clipIds === []) {
            return [];
        }

        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipperId)
            ->where('type', ClipCreditService::CREDIT)->where('reference_type', 'clip')->whereIn('reference_id', $clipIds)
            ->where('created_at', '<', ClipperPayoutService::cutoff($period)->utc())
            ->distinct()->pluck('reference_id')->map(fn ($id) => (int) $id)->all();
    }

    private static function taken(): ClipRefused
    {
        return new ClipRefused('account_taken', 'This account is already connected to another PekanClip account.');
    }
}
