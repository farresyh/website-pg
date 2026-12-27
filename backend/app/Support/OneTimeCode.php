<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

/**
 * The one implementation of an emailed 6-digit code: 10 minutes, 5 guesses,
 * one use, stored as a hash. The caller owns the table (`code_hash`,
 * `expires_at`, `consumed_at`, `attempts`) and says who a code belongs to;
 * only the newest live code of that owner counts.
 */
final class OneTimeCode
{
    private const LENGTH_DIGITS = 6;

    public const EXPIRY_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    /**
     * @param  Builder<covariant Model>  $codes
     * @param  array<string, mixed>  $owner
     * @return string the plain code, never stored
     */
    public static function issue(Builder $codes, array $owner): string
    {
        $code = (string) random_int(10 ** (self::LENGTH_DIGITS - 1), (10 ** self::LENGTH_DIGITS) - 1);

        $codes->create([
            ...$owner,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
        ]);

        return $code;
    }

    /**
     * @param  Builder<covariant Model>  $codes
     * @param  array<string, mixed>  $owner
     */
    public static function redeem(Builder $codes, array $owner, string $code): bool
    {
        $issued = $codes->clone()
            ->where($owner)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();

        if ($issued === null) {
            return false;
        }

        // Wave 3 PR-B: claim an attempt slot atomically. A read-then-
        // increment let N parallel requests at attempts=4 each get a guess.
        $claimed = $codes->clone()
            ->whereKey($issued->getKey())
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');

        if ($claimed === 0 || ! Hash::check($code, (string) $issued->getAttribute('code_hash'))) {
            return false;
        }

        // Same for consumption: only one request may redeem the code.
        return $codes->clone()
            ->whereKey($issued->getKey())
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]) === 1;
    }
}
