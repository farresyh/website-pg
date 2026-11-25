<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-11-25 addendum, decision 1: one ZIP per version of a month
 * close for the outside accountant. A reopen voids them; a later version
 * (late proof added) keeps the earlier one. Files are never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('month_end_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounting_period_close_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20);
            $table->string('reason', 200);
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('built_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->unique(['accounting_period_close_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('month_end_packs');
    }
};
