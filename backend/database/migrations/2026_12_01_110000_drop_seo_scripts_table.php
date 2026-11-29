<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-151 decision 18: `seo_scripts` (ADR-029's admin free-text <script>
 * feed) has had no reader since ADR-101 decision 9 removed it, and it was
 * empty on production on 2026-11-29. Dropped with its model.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('seo_scripts');
    }

    /** The table as it stood before the drop (ADR-072 renamed its owner column to `affiliate_id`). */
    public function down(): void
    {
        Schema::create('seo_scripts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_id')->nullable()->constrained('affiliates')->cascadeOnDelete();
            $table->string('name');
            $table->enum('location', ['head', 'body_end']);
            $table->text('code');
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }
};
