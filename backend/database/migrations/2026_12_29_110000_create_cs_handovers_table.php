<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-12-26 addendum, decisions 8 and 10: chats the assistant handed
 * to staff, and the staff hours, reminder and customer texts that go with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_handovers', function (Blueprint $table) {
            $table->id();
            $table->char('chat_hash', 64);
            // chat_hash while open, null once closed: at most one open handover per chat.
            $table->char('open_key', 64)->nullable()->unique();
            $table->string('reason', 20);
            $table->string('order_number', 32)->nullable();
            $table->foreignId('affiliate_id')->nullable()->constrained();
            $table->string('customer_name', 100)->nullable();
            $table->char('phone_last4', 4)->nullable();
            // The customer's own words, masked (CsTextRedactor).
            $table->text('summary');
            $table->timestamp('opened_at');
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_by', 20)->nullable();
            $table->timestamps();
            $table->index('chat_hash');
            $table->index(['closed_at', 'opened_at']);
            $table->index('affiliate_id');
        });

        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->char('staff_opens_at', 5)->default('11:00')->after('takeover_hours');
            $table->char('staff_closes_at', 5)->default('02:00')->after('staff_opens_at');
            $table->unsignedSmallInteger('handover_remind_minutes')->default(30)->after('staff_closes_at');
            $table->unsignedSmallInteger('handover_give_up_hours')->default(24)->after('handover_remind_minutes');
            $table->string('handover_text_open', 500)->default('Okay boss, saya dah pass pada team. Nanti diorang check dan balas dalam chat ni ya 🙏')->after('handover_give_up_hours');
            $table->string('handover_text_closed', 500)->default('Okay boss, saya dah pass pada team. Team kami online pukul {opens}, nanti diorang terus check dan balas sini ya 🙏')->after('handover_text_open');
        });
    }

    public function down(): void
    {
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->dropColumn(['staff_opens_at', 'staff_closes_at', 'handover_remind_minutes', 'handover_give_up_hours', 'handover_text_open', 'handover_text_closed']);
        });
        Schema::dropIfExists('cs_handovers');
    }
};
