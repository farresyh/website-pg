<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-151 decision 13: one server-side event to one vendor for one order or membership attempt. */
class TrackingDelivery extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = ['subject_type', 'subject_id', 'affiliate_id', 'vendor', 'event', 'status', 'attempts', 'last_error', 'sent_at'];

    protected $casts = [
        'attempts' => 'integer',
        'sent_at' => 'datetime',
    ];
}
