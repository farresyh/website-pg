<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-136 decision 33: the customer-support assistant's one settings row
 * (created by its migration), edited on the admin CS Assistant page by a
 * super_admin. Off does nothing, Shadow drafts and sends nothing, Live sends
 * (decision 11), in every category except `categories_off`.
 */
class CsAssistantSettings extends Model
{
    public const MODE_OFF = 'off';

    public const MODE_SHADOW = 'shadow';

    public const MODE_LIVE = 'live';

    public const MODES = [self::MODE_OFF, self::MODE_SHADOW, self::MODE_LIVE];

    protected $fillable = [
        'mode', 'categories_off', 'answer_model', 'judge_model', 'reassure_minutes', 'handover_minutes', 'manual_handover_minutes',
        'burst_wait_seconds', 'takeover_hours',
        'staff_opens_at', 'staff_closes_at', 'handover_remind_minutes', 'handover_give_up_hours', 'handover_text_open', 'handover_text_closed', 'picture_text',
        'daily_cost_cap_sen', 'live_min_drafts', 'live_min_accuracy_pct', 'live_handover_window_days', 'cost_cap_tripped_at', 'updated_by',
    ];

    protected $casts = [
        'categories_off' => 'array',
        'reassure_minutes' => 'integer',
        'handover_minutes' => 'integer',
        'manual_handover_minutes' => 'integer',
        'burst_wait_seconds' => 'integer',
        'takeover_hours' => 'integer',
        'handover_remind_minutes' => 'integer',
        'handover_give_up_hours' => 'integer',
        'daily_cost_cap_sen' => 'integer',
        'live_min_drafts' => 'integer',
        'live_min_accuracy_pct' => 'integer',
        'live_handover_window_days' => 'integer',
        'cost_cap_tripped_at' => 'datetime',
    ];

    public static function current(): self
    {
        return self::query()->firstOrFail();
    }

    public function live(): bool
    {
        return $this->mode === self::MODE_LIVE;
    }

    /** 2026-12-26 addendum, 1: a reply the model gave no category counts as "other". */
    public function answers(?string $category): bool
    {
        return ! in_array($category ?? 'other', $this->categories_off ?? [], true);
    }
}
