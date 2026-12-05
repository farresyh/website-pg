<?php

use App\Services\Payment\PaymentSurface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-022 2026-12-04 addendum, decision 14: one switch per surface a
     * method is offered on. Default true keeps every existing row offered
     * everywhere, as today; a new method's own migration sets its surfaces.
     */
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            foreach (PaymentSurface::cases() as $surface) {
                $table->boolean($surface->column())->default(true);
            }
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn(array_map(fn (PaymentSurface $s) => $s->column(), PaymentSurface::cases()));
        });
    }
};
