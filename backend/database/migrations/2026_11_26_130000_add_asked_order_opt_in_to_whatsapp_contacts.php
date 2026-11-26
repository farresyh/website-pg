<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-116 second 2026-11-26 addendum: a message naming an order opts in that
 * order's checkout number. `opt_in_order_id` is the asked order (for the
 * one-time explanation line), `explained_at` when that line was queued; the
 * platform switch is the brake (decision 6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->foreignId('opt_in_order_id')->nullable()->after('opt_in_source')->constrained('orders')->nullOnDelete();
            $table->timestamp('explained_at')->nullable()->after('opt_in_order_id');
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('opt_in_checkout_on_order_message')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opt_in_order_id');
            $table->dropColumn('explained_at');
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('opt_in_checkout_on_order_message');
        });
    }
};
