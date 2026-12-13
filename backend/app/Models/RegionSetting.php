<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-154 decision 6: what the founder tunes per foreign region, under /middleware. */
class RegionSetting extends Model
{
    public const SOURCE_OFF = 'off';

    public const SOURCE_HITPAY_PROBE = 'hitpay_probe';

    public const SOURCE_OPEN_ER_API = 'open_er_api';

    public const SOURCES = [self::SOURCE_OFF, self::SOURCE_HITPAY_PROBE, self::SOURCE_OPEN_ER_API];

    protected $primaryKey = 'region';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['quote_source', 'buffer_bps'];

    protected function casts(): array
    {
        return ['buffer_bps' => 'integer'];
    }
}
