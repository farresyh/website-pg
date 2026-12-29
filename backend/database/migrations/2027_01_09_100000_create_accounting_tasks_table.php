<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-083 2026-12-29 addendum, decision 15: accounting work too long for a web request. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            // Held while the same work must not be asked for twice; null after. Unique, so two requests at once make one task.
            $table->string('active_key', 80)->nullable()->unique();
            $table->json('params');
            $table->string('status', 10)->default('pending');
            $table->longText('result')->nullable();
            $table->string('path')->nullable();
            $table->string('filename')->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_tasks');
    }
};
