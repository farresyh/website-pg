<?php

namespace App\Services\Clipper;

use App\Models\PlatformSettings;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipTermsService;

/**
 * ADR-148 F8, PR 8 addendum G3: every rule the clipper site shows, from one place. The landing
 * page, sidebar, campaign page and earnings page render this object; none of them types a number.
 */
final class ClipperRules
{
    /** Decision 38: payouts are transferred on the 1st to the 7th of the month (Malaysia). */
    public const PAYOUT_FIRST_DAY = 1;

    public const PAYOUT_LAST_DAY = 7;

    /** @return array<string, mixed> */
    public static function current(): array
    {
        $settings = PlatformSettings::current();

        return [
            'rate_min_sen' => ClipTermsService::MIN_RATE_SEN,
            'rate_max_sen' => ClipTermsService::MAX_RATE_SEN,
            'tracking_days' => ClipSubmissionService::TRACKING_DAYS,
            'payout_first_day' => self::PAYOUT_FIRST_DAY,
            'payout_last_day' => self::PAYOUT_LAST_DAY,
            'payout_min_my_sen' => $settings->clip_payout_min_my_sen,
            'payout_min_foreign_sen' => $settings->clip_payout_min_foreign_sen,
            'tt_fee_sen' => $settings->clip_tt_fee_sen,
            'first_clips_reviewed' => $settings->clip_review_first_n,
            'platform_fee' => false,
            'support_email' => (string) config('services.clippers.support_email'),
        ];
    }
}
