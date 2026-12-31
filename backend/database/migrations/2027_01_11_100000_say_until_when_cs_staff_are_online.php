<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-12-31 addendum, 4: a customer who writes outside staff hours
 * hears from when until when the team is online. Only the untouched default
 * is replaced; a text written in the panel stays.
 */
return new class extends Migration
{
    public const OLD = 'Okay boss, saya dah pass pada team. Team kami online pukul {opens}, nanti diorang terus check dan balas sini ya 🙏';

    public const NEW = 'Okay boss, saya dah pass pada team. Team kami online dari {opens} sampai {closes}, nanti diorang check, selesaikan dan balas sini ya 🙏';

    public function up(): void
    {
        $this->replace(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->replace(self::NEW, self::OLD);
    }

    private function replace(string $from, string $to): void
    {
        Schema::table('cs_assistant_settings', fn (Blueprint $table) => $table->string('handover_text_closed', 500)->default($to)->change());
        DB::table('cs_assistant_settings')->where('handover_text_closed', $from)->update(['handover_text_closed' => $to]);
    }
};
