<?php

namespace App\Services\Reseller;

use RuntimeException;

/**
 * ADR-159: the portal's order was not placed and nothing was charged. The
 * portal reacts to `$errorCode`, never to the wording.
 */
final class PortalOrderRefusedException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     * @param  ?string  $field  the form field the message belongs to
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $details = [],
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }
}
