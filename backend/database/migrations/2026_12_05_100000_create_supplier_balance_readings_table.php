<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-12-04 addendum: every supplier balance call is a reading,
 * beside our ledger at the same moment. `suppliers.balance` becomes the last
 * successful reading (`balance_checked_at`); `drift_alerted_at` is the
 * once-a-day claim for the drift email, like `low_balance_alerted_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_balance_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->timestamp('taken_at');
            $table->string('source', 20);
            $table->string('outcome', 20);
            $table->decimal('reported_balance', 20, 4)->nullable();
            $table->decimal('ledger_balance', 20, 4);
            $table->unsignedInteger('ledger_entries');
            $table->json('in_flight');
            $table->boolean('is_drifted')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'taken_at']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->timestamp('balance_checked_at')->nullable()->after('balance');
            $table->timestamp('drift_alerted_at')->nullable()->after('low_balance_alerted_at');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['balance_checked_at', 'drift_alerted_at']);
        });
        Schema::dropIfExists('supplier_balance_readings');
    }
};
