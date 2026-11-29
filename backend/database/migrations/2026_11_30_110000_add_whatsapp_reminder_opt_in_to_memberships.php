<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-068 2026-11-29 addendum, decisions 6 and 20: each membership's code
 * for "MEMBER REMIND ON <host> <code>" (backfilled here, not lazily, so the
 * one create path and this migration are the only writers besides the
 * rotation on opt-in), and the Settings switch, off until the founder
 * turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('whatsapp_opt_in_code', 12)->nullable()->unique();
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('membership_whatsapp_reminders_enabled')->default(false);
        });

        // Frozen copy of Membership::newOptInCode(), so this migration never changes with the model.
        $used = [];
        foreach (DB::table('memberships')->whereNull('whatsapp_opt_in_code')->pluck('id') as $id) {
            do {
                $code = 'M-'.implode('', array_map(fn () => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'[random_int(0, 31)], range(1, 6)));
            } while (isset($used[$code]));
            $used[$code] = true;
            DB::table('memberships')->where('id', $id)->update(['whatsapp_opt_in_code' => $code]);
        }
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('membership_whatsapp_reminders_enabled');
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropUnique(['whatsapp_opt_in_code']);
            $table->dropColumn('whatsapp_opt_in_code');
        });
    }
};
