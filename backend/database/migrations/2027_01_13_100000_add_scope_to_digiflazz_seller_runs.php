<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-146 2027-01-01 addendum (run scope): the Digiflazz group a Run now covers; null is every SKU. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digiflazz_seller_runs', function (Blueprint $table) {
            $table->string('scope')->nullable()->after('trigger');
        });
    }

    public function down(): void
    {
        Schema::table('digiflazz_seller_runs', function (Blueprint $table) {
            $table->dropColumn('scope');
        });
    }
};
