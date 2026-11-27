<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-141 decision 26 (item 187 PR 4b): who asked to be told when Night
 * Market opens, per brand and channel, with when and how they asked
 * (PDPA: a marketing consent apart from receipts, ADR-116). `address` is
 * the lower-cased email, or the WhatsApp phone (else its privacy-id chat).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('night_market_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_id')->constrained()->restrictOnDelete();
            $table->string('channel', 10);
            $table->string('address', 191);
            $table->string('source', 20);
            $table->timestamp('opted_in_at');
            $table->timestamp('opted_out_at')->nullable();
            // The week (its Friday) the "it's open" email went for: a rerun never sends twice.
            $table->date('last_sent_week')->nullable();
            $table->timestamps();

            $table->unique(['affiliate_id', 'channel', 'address'], 'nm_alerts_brand_channel_address_unique');
            $table->index(['channel', 'address'], 'nm_alerts_channel_address_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('night_market_alerts');
    }
};
