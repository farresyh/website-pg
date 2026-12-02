<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-148 decision 27, S22, T17: the KOL's written OK to clip their content, a file on the
 * accounting disk. Append-only; the newest row is the one in force. Written only by ClipTermsService.
 */
class CampaignClipKolOk extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['campaign_id' => 'integer', 'ok_on' => 'date'];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'uploaded_by');
    }
}
