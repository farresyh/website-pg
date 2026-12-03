<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-022 2026-11-14 and 2026-12-03 addenda: `method_key` names the real method, not the
 * gateway (`fpx`, not `fpx_chip`), so the one-active-row-per-method guard stops a second
 * gateway's FPX row going live beside CHIP's. Idempotent; three rows on production.
 */
return new class extends Migration
{
    private const RENAMES = [
        'fpx_chip' => 'fpx',
        'fpx_chip_b2b1' => 'fpx_b2b1',
        'duitnow_qr_chip' => 'duitnow_qr',
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $old => $new) {
            DB::table('payment_methods')->where('method_key', $old)->update(['method_key' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::RENAMES as $old => $new) {
            DB::table('payment_methods')->where('gateway', 'chip')->where('method_key', $new)->update(['method_key' => $old]);
        }
    }
};
