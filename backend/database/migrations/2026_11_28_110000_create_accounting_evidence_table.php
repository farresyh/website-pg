<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-083 2026-11-25 addendum, decision 6: late proof and written reasons
 * for any record that moved real money, kept apart from those records
 * because they are append-only. Append-only itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_evidence', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('path')->nullable();
            $table->string('original_name')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_evidence');
    }
};
