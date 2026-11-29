<?php

namespace App\Services\Tracking;

use App\Models\Affiliate;
use App\Models\TrackingContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ADR-151 decision 12: stores the attribution context for a new order or
 * membership attempt, after its transaction. Best-effort: a failure here is
 * logged and never fails the checkout. One row per subject; an idempotent
 * repeat of the same checkout keeps the first. Owned brands only: an
 * Affiliate's purchases are never sent server-side, so its customers' IP
 * and cookie IDs are not kept at all.
 */
final class TrackingContextRecorder
{
    /** @param  array<string, mixed>|null  $tracking  the validated `tracking` object */
    public function record(?Affiliate $brand, string $subjectType, int $subjectId, ?array $tracking, Request $request): void
    {
        if ($brand === null || ! $brand->is_owned) {
            return;
        }

        try {
            TrackingContext::query()->firstOrCreate(
                ['subject_type' => $subjectType, 'subject_id' => $subjectId],
                [
                    'ga_client_id' => $tracking['ga_client_id'] ?? null,
                    'ga_session_id' => $tracking['ga_session_id'] ?? null,
                    'fbp' => $tracking['fbp'] ?? null,
                    'fbc' => $tracking['fbc'] ?? null,
                    'ttp' => $tracking['ttp'] ?? null,
                    'ttclid' => $tracking['ttclid'] ?? null,
                    'page_path' => $tracking['page_path'] ?? null,
                    'ip' => $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 512) ?: null,
                ],
            );
        } catch (Throwable $e) {
            Log::warning('Tracking context not stored', ['subject_type' => $subjectType, 'subject_id' => $subjectId, 'error' => $e->getMessage()]);
        }
    }
}
