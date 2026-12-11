<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-110 PR-C — mirrors `Supplier` (ADR-046, SUPP-5) verbatim: same
 * `encrypted:array` cast, same `$hidden` treatment so `api_config`
 * never leaks via a plain `toArray()`/`toJson()`.
 */
class PaymentGateway extends Model
{
    protected $fillable = [
        'gateway_key',
        'api_config',
        'settlement_alert_days',
        'last_synced_at',
        'last_sync_balance_sen',
        'last_paid_webhook_at',
    ];

    /** ADR-022 2026-12-04 addendum, decision 25: CHIP's agreed 3 days, until the panel says otherwise. */
    public const DEFAULT_SETTLEMENT_ALERT_DAYS = 3;

    protected $hidden = [
        'api_config',
    ];

    protected $casts = [
        'api_config' => 'encrypted:array',
        'settlement_alert_days' => 'integer',
        'last_synced_at' => 'datetime',
        'last_sync_balance_sen' => 'integer',
        'last_paid_webhook_at' => 'datetime',
    ];

    public static function settlementAlertDays(string $gatewayKey): int
    {
        return self::query()->where('gateway_key', $gatewayKey)->value('settlement_alert_days') ?? self::DEFAULT_SETTLEMENT_ALERT_DAYS;
    }
}
