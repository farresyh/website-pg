<?php

namespace App\Services\Clip;

use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * ADR-148 decision 20, S7: the one writer of a clipper's connected platform accounts.
 * One platform account belongs to one clipper, ever (the unique HMAC is the race guard);
 * a clipper connects up to three per platform. The connect flows (TikTok Login Kit, PR 7;
 * the YouTube channel code, after the audit) call connect() once they have proven ownership.
 */
final class ClipperPlatformAccountService
{
    public const MAX_PER_PLATFORM = 3;

    public function connect(Clipper $clipper, string $platform, string $externalId, ?string $displayName, ?string $avatarUrl): ClipperPlatformAccount
    {
        $hmac = ClipFingerprint::of($platform, $externalId);

        try {
            return DB::transaction(function () use ($clipper, $platform, $externalId, $displayName, $avatarUrl, $hmac) {
                Clipper::query()->lockForUpdate()->findOrFail($clipper->id);

                $account = ClipperPlatformAccount::query()->where('platform', $platform)->where('account_hmac', $hmac)->first();
                if ($account !== null && $account->clipper_id !== $clipper->id) {
                    throw self::taken();
                }

                if ($account?->disconnected_at === null && $account !== null) {
                    $account->forceFill(['display_name' => $displayName, 'avatar_url' => $avatarUrl])->save();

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
                ])->save();

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw self::taken();
        }
    }

    private static function taken(): ClipRefused
    {
        return new ClipRefused('account_taken', 'This account is already connected to another PekanClip account.');
    }
}
