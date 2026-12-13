<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-116 2026-12-13 addendum: the customer's phone read once, in its
 * country, stored beside the raw value on orders and vouchers. Plain
 * nullable columns (backend gotcha 10: no rebuild under the llm_report views).
 *
 * Existing rows get exactly what the system read from them until now: the
 * Malaysia-only rule `PhoneNumber::normalize()` had, frozen here so this
 * backfill never changes when the live reader does.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['orders', 'vouchers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('customer_phone_msisdn', 15)->nullable()->after('customer_phone');
            });

            DB::table($table)->whereNotNull('customer_phone')->select(['id', 'customer_phone'])->chunkById(500, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    $msisdn = self::legacyNormalize($row->customer_phone);
                    if ($msisdn !== null) {
                        DB::table($table)->where('id', $row->id)->update(['customer_phone_msisdn' => $msisdn]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['orders', 'vouchers'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('customer_phone_msisdn'));
        }
    }

    /** `PhoneNumber::normalize()` as it was before this migration (ADR-116 2026-10-30 addendum). */
    private static function legacyNormalize(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '60'.substr($digits, 1);
        } elseif (str_starts_with($digits, '1') && in_array(strlen($digits), [9, 10], true)) {
            $digits = '60'.$digits;
        }

        $length = strlen($digits);

        return $length >= 8 && $length <= 15 ? $digits : null;
    }
};
