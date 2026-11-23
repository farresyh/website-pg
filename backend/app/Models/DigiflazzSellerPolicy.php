<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-146 decision 2: Auto (no row), Trusted list or Manual, per game. */
class DigiflazzSellerPolicy extends Model
{
    protected $fillable = ['game_id', 'policy', 'trusted_sellers'];

    protected $casts = ['trusted_sellers' => 'array'];
}
