<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-148 decision 19: one row per clipper and Terms version accepted. */
class ClipperTermsAcceptance extends Model
{
    protected $fillable = ['clipper_id', 'terms_version', 'ip', 'accepted_at'];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime'];
    }
}
