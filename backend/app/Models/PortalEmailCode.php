<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-159 decision 4: a code emailed for one portal sign-in, deleted with it. Rules: `App\Support\OneTimeCode`. */
class PortalEmailCode extends Model
{
    protected $fillable = ['personal_access_token_id', 'code_hash', 'expires_at', 'consumed_at', 'attempts'];

    protected $hidden = ['code_hash'];

    protected $casts = ['expires_at' => 'datetime', 'consumed_at' => 'datetime', 'attempts' => 'integer'];
}
