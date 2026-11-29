<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-151 decision 12: what the checkout browser sent for attribution, plus
 * the request's IP and user agent. Personal data in breach scope, so it is
 * kept apart from `orders` and deleted after 30 days
 * (`app:prune-tracking-contexts`).
 */
class TrackingContext extends Model
{
    public const UPDATED_AT = null;

    public const RETENTION_DAYS = 30;

    protected $fillable = [
        'subject_type', 'subject_id', 'ga_client_id', 'ga_session_id', 'fbp', 'fbc', 'ttp', 'ttclid', 'page_path', 'ip', 'user_agent',
    ];
}
