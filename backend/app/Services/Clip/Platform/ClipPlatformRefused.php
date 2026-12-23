<?php

namespace App\Services\Clip\Platform;

use RuntimeException;

/** The platform answered, and refused: a bad code, a revoked or rotated refresh token, a rejected access token. */
class ClipPlatformRefused extends RuntimeException
{
    /**
     * @param  bool  $accessGone  the platform says the user's grant itself is gone (OAuth `invalid_grant`):
     *                            the only refusal the daily access check disconnects on (Y4)
     */
    public function __construct(string $message, public readonly bool $accessGone = false)
    {
        parent::__construct($message);
    }
}
