<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-116 2026-12-06 addendum, decisions 12 and 16, and its second
     * addendum, B: one receipt record per order, written with Paid, and the
     * Settings → Platform switch (off by default).
     */
    public function up(): void
    {
        Schema::create('order_payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('email');
            // Paid after the order had failed or been compensated: the receipt shows the amount only (decision 4).
            $table->boolean('after_failure')->default(false);
            $table->string('status', 16)->default('queued')->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('payment_receipt_email_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('payment_receipt_email_enabled');
        });

        Schema::dropIfExists('order_payment_receipts');
    }
};
