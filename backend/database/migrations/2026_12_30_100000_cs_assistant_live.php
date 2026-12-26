<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-136 2026-12-26 addendum, decisions 1, 3 and 11: the categories the
 * founder switched off, the text for a picture with no words, and on each
 * draft what came of it (the message sent, or the handover opened).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            // Null = every category answers, a new one included.
            $table->json('categories_off')->nullable()->after('mode');
            $table->string('picture_text', 500)->default('Boleh boss bagi nombor order? Nombor tu bermula dengan PG-, ada dalam email resit dari kami atau kat page order lepas bayar. Resit bank atau TNG takde nombor tu ya. Kalau tak jumpa, bagi email yang boss guna masa beli 🙏')->after('handover_text_closed');
        });

        Schema::table('cs_bot_drafts', function (Blueprint $table) {
            // Null = decided by code, no model was asked.
            $table->string('model', 60)->nullable()->change();
            $table->foreignId('customer_notification_id')->nullable()->after('error')->constrained()->nullOnDelete();
            $table->foreignId('cs_handover_id')->nullable()->after('customer_notification_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cs_bot_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cs_handover_id');
            $table->dropConstrainedForeignId('customer_notification_id');
        });
        Schema::table('cs_assistant_settings', function (Blueprint $table) {
            $table->dropColumn(['categories_off', 'picture_text']);
        });
    }
};
