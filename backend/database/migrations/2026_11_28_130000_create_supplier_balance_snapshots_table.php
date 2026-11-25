<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-11-25 addendum, decision 9: each API supplier's own balance
 * at the instant a month ends, beside our ledger's, in the supplier's
 * currency. One per supplier per month; the first one taken is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_balance_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->index()->constrained()->restrictOnDelete();
            $table->date('period_month');
            $table->timestamp('taken_at');
            $table->string('source', 20);
            $table->decimal('reported_balance', 20, 4)->nullable();
            $table->decimal('ledger_balance', 20, 4);
            $table->json('in_flight');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['supplier_id', 'period_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_balance_snapshots');
    }
};
