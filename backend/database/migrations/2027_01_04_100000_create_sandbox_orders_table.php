<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-160 decision 1: what a test order is meant to do, one row per test
 * order, never a column on `orders`. A test order with no row has no
 * supplier at all, so nothing is ever sent for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->string('scenario', 40);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_orders');
    }
};
