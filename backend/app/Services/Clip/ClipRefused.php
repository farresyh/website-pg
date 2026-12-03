<?php

namespace App\Services\Clip;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A clipper action refused for a reason the form shows (F5: one message per check). `reason`
 * is a stable code the PekanClip site maps to its ms/id/en copy; `message` is the English text.
 */
final class ClipRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['reason' => $this->reason, 'message' => $this->getMessage()], 422);
    }
}
